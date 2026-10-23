<?php

namespace App\Support;

use Highlight\Highlighter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Code in exam content: ```python fenced blocks``` and `inline code`.
 *
 * Code is cut out of a field before anything else reads it — the $…$ maths,
 * ^{} and _{} markup and the LaTeX repairs would all mangle it otherwise (a
 * shell "$HOME", a Python "a_{i}" or a regex "\(" are code, not maths) — and
 * put back at the end as highlighted HTML. Colours are inline styles, so the
 * same HTML reads right in dompdf and PhpWord with no stylesheet.
 *
 * The web frontend mirrors this in lib/codeMarkup.ts (highlight.js, the same
 * grammars and palette).
 */
final class CodeMarkup
{
    /** The languages exams use, by the names a fence may give them. */
    private const ALIASES = [
        'python' => 'python', 'py' => 'python', 'python3' => 'python',
        'javascript' => 'javascript', 'js' => 'javascript', 'jsx' => 'javascript',
        'typescript' => 'typescript', 'ts' => 'typescript',
        'java' => 'java',
        'c' => 'cpp', 'cpp' => 'cpp', 'c++' => 'cpp', 'h' => 'cpp',
        'csharp' => 'cs', 'c#' => 'cs', 'cs' => 'cs',
        'sql' => 'sql', 'mysql' => 'sql', 'postgresql' => 'sql',
        'html' => 'xml', 'xml' => 'xml',
        'css' => 'css',
        'bash' => 'bash', 'sh' => 'bash', 'shell' => 'bash',
        'php' => 'php',
        'go' => 'go', 'kotlin' => 'kotlin', 'ruby' => 'ruby', 'pascal' => 'delphi', 'delphi' => 'delphi',
    ];

    /**
     * A block with no language is guessed among the languages schools teach,
     * in this order on a tie (CSS, Go… won short C++ and Pascal with the
     * wrong colours). The frontend's AUTO_LANGUAGES is the same list.
     */
    private const AUTO = ['python', 'cpp', 'java', 'cs', 'delphi', 'javascript', 'sql', 'xml', 'php', 'bash'];

    /** The weakest guess still coloured: a few keywords are enough inside a code block. */
    private const AUTO_MIN_RELEVANCE = 2;

    /** Fence languages that mean "not code": a model wrapping its whole answer. */
    private const WRAPPERS = ['', 'json', 'text', 'txt', 'markdown', 'md', 'latex', 'tex', 'math'];

    /** A GitHub-like light palette, readable on paper in colour and in grey. */
    private const PALETTE = [
        'keyword' => '#cf222e', 'selector-tag' => '#cf222e', 'meta-keyword' => '#cf222e', 'doctag' => '#cf222e',
        'built_in' => '#8250df', 'title' => '#8250df', 'section' => '#8250df', 'selector-id' => '#8250df',
        'string' => '#0a3069', 'regexp' => '#0a3069', 'meta-string' => '#0a3069', 'template-tag' => '#0a3069',
        'number' => '#0550ae', 'literal' => '#0550ae', 'symbol' => '#0550ae', 'attr' => '#0550ae',
        'attribute' => '#0550ae', 'meta' => '#0550ae', 'type' => '#953800', 'variable' => '#953800',
        'template-variable' => '#953800', 'selector-class' => '#953800', 'name' => '#116329', 'tag' => '#116329',
        'comment' => '#6e7781', 'quote' => '#6e7781',
    ];

    private const ITALIC = ['comment', 'quote'];

    public const MONO = "font-family: 'DejaVu Sans Mono', monospace;";

    /** Fenced block (language optional, newline optional) or `inline`. */
    private const PATTERN = '/```[ \t]*([A-Za-z0-9_+#.-]*)[ \t]*\r?\n(.*?)\r?\n?[ \t]*```|```(.+?)```|`([^`\n]+)`/s';

    /**
     * A model sometimes wraps a whole field in ```json … ``` or ```text … ```:
     * that fence is unwrapped. A fence naming a programming language, or one
     * inside the text, is code and stays.
     */
    public static function unwrap(string $source): string
    {
        $trimmed = trim($source);
        if (preg_match('/\A```[ \t]*([A-Za-z0-9_+#.-]*)[ \t]*\r?\n(.*?)\r?\n?[ \t]*```\z/s', $trimmed, $m) === 1
            && in_array(strtolower($m[1]), self::WRAPPERS, true)
            && ! str_contains($m[2], '```')) {
            return trim($m[2]);
        }

        return $trimmed;
    }

    /**
     * Swap every code span for a "\x00C{n}\x00" placeholder.
     *
     * @param  list<array{block: bool, lang: ?string, code: string, raw: string}>  $slots  filled in
     */
    public static function extract(string $source, ?array &$slots): string
    {
        $slots = [];
        if (! str_contains($source, '`')) {
            return $source;
        }

        return preg_replace_callback(self::PATTERN, function (array $m) use (&$slots): string {
            if (($m[4] ?? '') !== '') {
                $slots[] = ['block' => false, 'lang' => null, 'code' => $m[4], 'raw' => $m[0]];
            } elseif (($m[3] ?? '') !== '') {
                $slots[] = ['block' => true, 'lang' => null, 'code' => trim($m[3], "\r\n"), 'raw' => $m[0]];
            } else {
                $slots[] = ['block' => true, 'lang' => $m[1] !== '' ? $m[1] : null, 'code' => $m[2], 'raw' => $m[0]];
            }

            return "\x00C".(count($slots) - 1)."\x00";
        }, $source) ?? $source;
    }

    /**
     * Put the code back, rendered. Works on escaped HTML: placeholders survive
     * escaping. Inline code is coloured in $inlineLang (the question's, see CodeLanguage).
     */
    public static function restore(string $html, array $slots, ?string $inlineLang = null): string
    {
        if ($slots === []) {
            return $html;
        }

        return preg_replace_callback('/\x00C(\d+)\x00/', function (array $m) use ($slots, $inlineLang): string {
            $slot = $slots[(int) $m[1]] ?? null;
            if ($slot === null) {
                return '';
            }

            return $slot['block'] ? self::block($slot['code'], $slot['lang']) : self::inline($slot['code'], $inlineLang);
        }, $html) ?? $html;
    }

    /** The text with code removed — for questions like "is there maths in here?". */
    public static function without(string $source): string
    {
        return (string) preg_replace("/\x00C\d+\x00/", ' ', self::extract($source, $slots));
    }

    /**
     * Names in code made ASCII, the way programmers write them: siyahı ->
     * siyahi, cəm -> cem, сумма -> summa. Only the code's own names change;
     * string literals and comments keep any alphabet, and the text around
     * the code is untouched. The prompt asks for this — this makes it so.
     */
    public static function asciiNames(string $source): string
    {
        if (! str_contains($source, '`') || ! preg_match('/[^\x00-\x7F]/', $source)) {
            return $source;
        }

        $text = self::extract($source, $slots);

        return (string) preg_replace_callback('/\x00C(\d+)\x00/', function (array $m) use ($slots): string {
            $slot = $slots[(int) $m[1]];
            $code = self::asciiCode($slot['code']);

            return $code === $slot['code'] ? $slot['raw'] : str_replace($slot['code'], $code, $slot['raw']);
        }, $text);
    }

    private static function asciiCode(string $code): string
    {
        // Strings and comments are kept whole; everything between them is code.
        $parts = preg_split(
            '/("(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|#[^\n]*|\/\/[^\n]*|--[^\n]*)/u',
            $code, -1, PREG_SPLIT_DELIM_CAPTURE,
        ) ?: [$code];

        $renamed = [];
        $rename = function (array $w) use (&$renamed): string {
            if (! preg_match('/[^\x00-\x7F]/', $w[0])) {
                return $w[0];
            }

            return $renamed[$w[0]] = Str::ascii($w[0]);
        };

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = (string) preg_replace_callback('/[\p{L}_][\p{L}\p{N}_]*/u', $rename, $part);
            }
        }

        // An f-string's {name} is code inside the string: it follows the rename.
        if ($renamed !== []) {
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1 && str_contains($part, '{')) {
                    $parts[$i] = (string) preg_replace_callback('/\{[^{}]*\}/u', fn (array $b): string => (string) preg_replace_callback(
                        '/[\p{L}_][\p{L}\p{N}_]*/u',
                        fn (array $w): string => $renamed[$w[0]] ?? $w[0],
                        $b[0],
                    ), $part);
                }
            }
        }

        return implode('', $parts);
    }

    public static function block(string $code, ?string $lang): string
    {
        return '<pre class="code" style="'.self::MONO.' font-size: 9.5pt; line-height: 1.35; background-color: #f6f8fa; '
            .'border: 1px solid #d0d7de; padding: 6px 8px; margin: 4px 0; white-space: pre-wrap; font-weight: normal; color: #1f2328;">'
            // The page's own `code` rule (and a bold question) must not reach in.
            .'<code style="'.self::MONO.' font-size: 1em; font-weight: normal; background: none; padding: 0; border: 0;">'
            .self::highlight($code, $lang).'</code></pre>';
    }

    /**
     * Inline code, coloured only in a language it was given: a snippet like
     * `x = 5` is too short to guess, so without one it stays plain.
     */
    public static function inline(string $code, ?string $lang = null): string
    {
        $body = self::language($lang) !== null ? self::highlight($code, $lang) : e($code);

        return '<code style="'.self::MONO.' font-size: 0.92em; font-weight: normal; background-color: #f0f2f5;">'.$body.'</code>';
    }

    /** The highlighter's name for a fence language or alias (py, c++, C#…), or null. */
    public static function language(?string $lang): ?string
    {
        return self::ALIASES[strtolower(trim((string) $lang))] ?? null;
    }

    /** The language a code block with none is coloured as (the guess highlight() makes), or null. */
    public static function guess(string $code): ?string
    {
        try {
            $result = self::highlighter()->highlightAuto(str_replace("\t", '    ', rtrim($code, "\r\n")), self::AUTO);
        } catch (Throwable) {
            return null;
        }

        return $result->relevance >= self::AUTO_MIN_RELEVANCE ? ($result->language ?: null) : null;
    }

    /** Escaped code with coloured spans; plain escaped text for an unknown language. */
    public static function highlight(string $code, ?string $lang): string
    {
        $code = str_replace("\t", '    ', rtrim($code, "\r\n"));
        $language = self::language($lang);

        try {
            $highlighter = self::highlighter();
            if ($language !== null) {
                $html = $highlighter->highlight($language, $code)->value;
            } else {
                $result = $highlighter->highlightAuto($code, self::AUTO);
                // No keyword at all (prose, a lone number) stays plain.
                $html = $result->relevance >= self::AUTO_MIN_RELEVANCE ? $result->value : e($code);
            }
        } catch (Throwable) {
            return e($code);
        }

        return self::inlineStyles($html);
    }

    /** One highlighter with just the languages exams use, loaded once per process. */
    private static function highlighter(): Highlighter
    {
        static $registered = false;
        if (! $registered) {
            $dir = dirname((string) (new \ReflectionClass(Highlighter::class))->getFileName()).'/languages/';
            foreach (array_unique(self::ALIASES) as $language) {
                Highlighter::registerLanguage($language, $language === 'python' ? self::python($dir.'python.json') : $dir.$language.'.json', true);
            }
            $registered = true;
        }

        return new Highlighter(false);
    }

    /**
     * Python's words as the web colours them (highlight.js 11): print, int,
     * input… are built-ins there, and highlight.php's 9.x grammar knew none of
     * them — `int(input())` printed plain beside a coloured screen.
     */
    private const PYTHON_WORDS = [
        'keyword' => 'and as assert async await break case class continue def del elif else except finally for from global if import in is lambda match nonlocal|10 not or pass raise return try while with yield',
        'built_in' => '__import__ abs aiter all anext any ascii bin bool breakpoint bytearray bytes callable chr classmethod compile complex delattr dict dir divmod enumerate eval exec filter float format frozenset getattr globals hasattr hash help hex id input int isinstance issubclass iter len list locals map max memoryview min next object oct open ord pow print property range repr reversed round set setattr slice sorted staticmethod str sum super tuple type vars zip',
        'literal' => '__debug__ Ellipsis False None NotImplemented True',
        'type' => 'Any Callable Coroutine Dict List Literal Generic Optional Sequence Set Tuple Type Union',
    ];

    /** The bundled Python grammar with PYTHON_WORDS, written once to a temp file (highlight.php reads grammars from files). */
    private static function python(string $bundled): string
    {
        $mode = json_decode((string) file_get_contents($bundled));
        if (! is_object($mode)) {
            return $bundled;
        }
        $mode->keywords = (object) self::PYTHON_WORDS;
        // Its last mode kept Python 2's statement apart from a print() call, leaving the call plain.
        $mode->contains = array_values(array_filter($mode->contains ?? [], fn ($m): bool => ($m->begin ?? null) !== '\b(print|exec)\('));
        $json = (string) json_encode($mode, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $file = sys_get_temp_dir().'/highlight-python-'.md5($json).'.json';
        if (! is_file($file)) {
            $tmp = $file.'.'.getmypid();
            file_put_contents($tmp, $json);
            rename($tmp, $file);
        }

        return $file;
    }

    /** highlight.php's class spans as inline-styled spans. */
    private static function inlineStyles(string $html): string
    {
        return preg_replace_callback('/<span class="hljs-([a-z_-]+)[^"]*">/', function (array $m): string {
            $color = self::PALETTE[$m[1]] ?? null;
            if ($color === null) {
                return '<span>';
            }

            return '<span style="color: '.$color.';'.(in_array($m[1], self::ITALIC, true) ? ' font-style: italic;' : '').'">';
        }, $html) ?? $html;
    }

    /**
     * Inline code made right for dompdf, which draws the background of an
     * inline element holding other elements (the colour spans) a line too
     * high — a grey box floating over the words — and gives those spans the
     * page's own font, not the code's. The grey goes on the innermost runs
     * instead, each in the code's font.
     */
    public static function forPdf(string $html): string
    {
        if (! str_contains($html, '<code')) {
            return $html;
        }
        $grey = 'background-color: #f0f2f5;';

        return preg_replace_callback('#<code style="([^"]*?)\s*'.preg_quote($grey, '#').'">(.*?)</code>#s', function (array $m) use ($grey): string {
            if (! str_contains($m[2], '<span')) {
                return $m[0];
            }
            $runs = '';
            foreach (preg_split('/(<[^>]+>)/', $m[2], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $runs .= str_starts_with($part, '<') ? $part : '<span style="'.self::MONO.' '.$grey.'">'.$part.'</span>';
            }

            // background: none — the page's own code rule would draw the box again.
            return '<code style="'.$m[1].' background: none;">'.$runs.'</code>';
        }, $html) ?? $html;
    }

    /**
     * Code made Word-safe. PhpWord's HTML reader has no <pre>, collapses
     * whitespace and writes a <br> where Word may drop it, so a block becomes
     * one paragraph per line — hard spaces for the indentation, colour spans
     * closed and reopened at each line end — and inline <code> a monospace span.
     */
    public static function forWord(string $html): string
    {
        if (! str_contains($html, '<code')) {
            return $html;
        }

        $mono = 'font-family: Courier New; font-size: 9.5pt;';

        $html = preg_replace_callback('#<pre class="code"[^>]*><code[^>]*>(.*?)</code></pre>#s', function (array $m) use ($mono): string {
            $lines = [];
            $line = '';
            $open = [];
            foreach (preg_split('/(<[^>]+>)/', $m[1], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
                if (str_starts_with($part, '</')) {
                    array_pop($open);
                    $line .= $part;
                } elseif (str_starts_with($part, '<')) {
                    $open[] = $part;
                    $line .= $part;
                } else {
                    $chunks = explode("\n", $part);
                    foreach ($chunks as $i => $chunk) {
                        if ($i > 0) {
                            $lines[] = $line.str_repeat('</span>', count($open));
                            $line = implode('', $open);
                        }
                        $line .= str_replace(' ', '&nbsp;', $chunk);
                    }
                }
            }
            $lines[] = $line;

            $paragraphs = array_map(
                fn (string $l): string => '<p style="margin-top: 0; margin-bottom: 0;"><span style="'.$mono.' background-color: #f6f8fa;">'
                    .(trim(strip_tags($l)) === '' ? '&nbsp;'.$l : $l).'</span></p>',
                $lines,
            );

            // Out of the surrounding paragraph and back into one after.
            return '</p>'.implode('', $paragraphs).'<p>';
        }, $html) ?? $html;

        // A block at the end of its paragraph leaves an empty one behind.
        $html = preg_replace('#<p>\s*</p>#', '', $html) ?? $html;

        // Inline code: its spaces kept too. Between two coloured words ("return" "None") a space is a text of its
        // own, and Word's reader drops a text that is only spaces: "return None" came out "returnNone".
        return preg_replace_callback('#<code style="[^"]*">(.*?)</code>#s', fn (array $m): string => '<span style="'.$mono.'">'
            .implode('', array_map(fn (string $part): string => str_starts_with($part, '<') ? $part : str_replace(' ', '&nbsp;', $part),
                preg_split('/(<[^>]+>)/', $m[1], -1, PREG_SPLIT_DELIM_CAPTURE) ?: []))
            .'</span>', $html) ?? $html;
    }
}
