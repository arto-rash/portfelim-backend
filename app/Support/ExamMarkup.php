<?php

namespace App\Support;

use App\Services\FigurePictures;
use Illuminate\Support\Str;

/**
 * Renders the lightweight exam markup teachers type (and the AI emits) into HTML.
 *
 * Supported syntax (everything else is treated as plain text and escaped):
 *   ^{...}   superscript   e.g.  x^{2}        -> x<sup>2</sup>
 *   _{...}   subscript     e.g.  H_{2}O       -> H<sub>2</sub>O
 *   $...$    LaTeX math     e.g.  $\frac12$    -> <img src="<renderer>">
 *   ```python … ```, `code`   code, highlighted (CodeMarkup) and untouched by the rest
 *
 * Sup/sub render fully offline. Only $...$ equations become images, through
 * MathImages (cached, prefetched in parallel by the exports).
 *
 * The web frontend mirrors this in lib/examMarkup.ts (KaTeX for the $...$ part).
 */
class ExamMarkup
{
    /** $codeLang: the question's code language (CodeLanguage), which colours its `inline code`. */
    public static function toHtml(string $source, ?string $codeLang = null): string
    {
        if ($source === '') {
            return '';
        }

        // A simple table in the markup (the AI writes a table of values so): rebuilt from its
        // rows and cells alone, each cell rendered as markup — escaped, with its equations.
        if (preg_match('#<table[^>]*>.*?</table>#is', $source) === 1) {
            $tables = [];
            $text = preg_replace_callback('#<table[^>]*>(.*?)</table>#is', function (array $m) use (&$tables, $codeLang): string {
                preg_match_all('#<tr[^>]*>(.*?)</tr>#is', $m[1], $rows);
                $body = '';
                foreach ($rows[1] as $row) {
                    preg_match_all('#<(t[hd])[^>]*>(.*?)</\1>#is', $row, $cells, PREG_SET_ORDER);
                    if ($cells === []) {
                        continue;
                    }
                    $body .= '<tr>'.implode('', array_map(
                        fn (array $c): string => sprintf('<%1$s style="border: 1px solid #555; padding: 3px 8px;">%2$s</%1$s>', strtolower($c[1]), self::toHtml(trim($c[2]), $codeLang)),
                        $cells,
                    )).'</tr>';
                }
                $tables[] = $body === '' ? '' : '<table border="1" style="border-collapse: collapse; margin: 4px 0;">'.$body.'</table>';

                return '%%TABLE'.(count($tables) - 1).'%%';
            }, $source) ?? $source;

            $html = preg_replace_callback('/%%TABLE(\d+)%%/', fn (array $m): string => $tables[(int) $m[1]] ?? '', self::toHtml($text, $codeLang)) ?? '';

            return preg_replace(['#<br />\s*(?=<table)#', '#(</table>)\s*<br />#'], ['', '$1'], $html) ?? $html;
        }

        // Pictures written as [[pic:{sha1}.jpg|280]] (text the AI rewrote keeps them so): set aside, embedded at the end.
        $pictures = [];
        $source = preg_replace_callback('/\[\[pic:('.InlinePictures::NAME.')(?:\|(\d+))?\]\]/', function (array $m) use (&$pictures): string {
            $pictures[] = self::pictureImg($m[1], (int) ($m[2] ?? 0), '');

            return '%%PIC'.(count($pictures) - 1).'%%';
        }, $source) ?? $source;
        if ($pictures !== []) {
            return self::tidyBreaks(preg_replace_callback('/%%PIC(\d+)%%/', fn (array $m): string => $pictures[(int) $m[1]] ?? '', self::toHtml($source, $codeLang)) ?? '');
        }

        // 0) Code first: nothing below may read inside it.
        $source = CodeMarkup::extract(CodeMarkup::unwrap($source), $code);
        $source = self::normalizeMarkup($source);

        // 1) Pull out $...$ math first so its raw LaTeX is never escaped or
        //    treated as sup/sub. Replace each with a null-byte placeholder.
        $math = [];
        $text = preg_replace_callback('/\$(.+?)\$/s', function (array $m) use (&$math): string {
            $i = count($math);
            $math[] = $m[1];

            return "\x00M{$i}\x00";
        }, $source) ?? $source;

        // 2) Escape everything else.
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // 3) Apply sup/sub markup (braces are plain ASCII, unaffected by escaping).
        $text = preg_replace('/\^\{([^{}]*)\}/', '<sup>$1</sup>', $text) ?? $text;
        $text = preg_replace('/_\{([^{}]*)\}/', '<sub>$1</sub>', $text) ?? $text;

        // 4) Preserve line breaks (xhtml <br /> — works in both dompdf and PhpWord).
        $text = nl2br($text);

        // 5) Swap the math placeholders for rendered equation images.
        $text = preg_replace_callback(
            '/\x00M(\d+)\x00/',
            fn (array $m): string => self::mathImg($math[(int) $m[1]] ?? ''),
            $text,
        ) ?? $text;

        // A block is on its own lines already; the breaks around it would be blank lines.
        $text = CodeMarkup::restore($text, $code, $codeLang);

        return preg_replace(['#<br />\s*(?=<pre class="code")#', '#(</code></pre>)<br />\s*#'], ['', '$1'], $text) ?? $text;
    }

    public static function hasMath(string $source): bool
    {
        return (bool) preg_match('/\$(.+?)\$/s', self::normalizeMarkup(CodeMarkup::without($source)));
    }

    /**
     * Applies $fix to the text around any code, leaving the code byte for byte.
     *
     * @param  callable(string): string  $fix
     */
    private static function outsideCode(string $s, callable $fix): string
    {
        $text = CodeMarkup::extract($s, $code);
        $text = $fix($text);

        return $code === [] ? $text : (preg_replace_callback(
            '/\x00C(\d+)\x00/',
            fn (array $m): string => $code[(int) $m[1]]['raw'] ?? '',
            $text,
        ) ?? $text);
    }

    /**
     * Repair LaTeX commands corrupted into control characters. When a model
     * under-escapes its JSON ("\frac" not "\\frac"), json_decode reads the lone
     * backslash as an escape: \f -> form feed, \b -> backspace, \t -> tab,
     * \n -> newline, \r -> carriage return — so "\frac" becomes form-feed+"rac"
     * and KaTeX/CodeCogs render it red/raw. Form feed and backspace never occur
     * in real text, so restore them anywhere; tab/newline/CR are legitimate
     * whitespace, so restore them only inside a $...$ span. Idempotent — safe to
     * call on already-clean content (this also runs at render time as a net).
     */
    public static function fixMathControlChars(string $s): string
    {
        return self::outsideCode($s, self::fixControlChars(...));
    }

    private static function fixControlChars(string $s): string
    {
        $s = strtr($s, ["\x0C" => '\\f', "\x08" => '\\b']);

        if (! str_contains($s, '$')) {
            return $s;
        }

        return preg_replace_callback('/\$[^$]*\$/', function (array $m): string {
            return strtr($m[0], ["\x09" => '\\t', "\x0A" => '\\n', "\x0D" => '\\r']);
        }, $s) ?? $s;
    }

    /**
     * Normalize the many ways the model writes math into our canonical $...$ form:
     * rewrites \[ \], \( \) and $$ $$ to $ $. Code is left exactly as written.
     */
    public static function normalizeMarkup(string $source): string
    {
        return self::outsideCode($source, self::normalizeMath(...));
    }

    private static function normalizeMath(string $source): string
    {
        $source = self::fixControlChars($source);

        $toDollar = fn (array $m): string => '$'.$m[1].'$';
        $source = preg_replace_callback('/\$\$(.+?)\$\$/s', $toDollar, $source) ?? $source;
        $source = preg_replace_callback('/\\\\\[(.+?)\\\\\]/s', $toDollar, $source) ?? $source;
        $source = preg_replace_callback('/\\\\\((.+?)\\\\\)/s', $toDollar, $source) ?? $source;

        return $source;
    }

    /**
     * Render stored content to export HTML. The editor saves rich HTML (bold,
     * italic, sup/sub + <span data-latex> equation nodes); the AI and untouched
     * fields use the lightweight markup. Auto-detects which and renders both.
     * $codeLang colours inline code (the question's language, CodeLanguage).
     */
    public static function render(string $content, ?string $codeLang = null): string
    {
        return self::looksLikeHtml($content)
            ? self::htmlToExport($content, $codeLang)
            : self::toHtml($content, $codeLang);
    }

    /**
     * Markdown (AI materials) -> HTML. Math in $...$ is protected from the
     * markdown parser (underscores would become emphasis), then rendered as
     * embedded images ($mathAsImages, for PDF/DOCX) or KaTeX-ready spans
     * (for the web app).
     */
    public static function markdownToHtml(string $markdown, bool $mathAsImages = false): string
    {
        // Code is cut out first (its $ and _ are not maths) and rendered by
        // CodeMarkup, so it is highlighted here exactly as in exams.
        $markdown = CodeMarkup::extract(CodeMarkup::unwrap($markdown), $code);
        $markdown = self::normalizeMarkup($markdown);
        $markdown = preg_replace('/\x00C(\d+)\x00/', '%%CODE$1%%', $markdown) ?? $markdown;

        $math = [];
        $markdown = preg_replace_callback('/\$([^$\n]+)\$/', function (array $m) use (&$math): string {
            $token = '%%MATH'.count($math).'%%';
            $math[$token] = $m[1];

            return $token;
        }, $markdown) ?? $markdown;

        $html = (string) Str::markdown($markdown, [
            'html_input' => 'strip', // AI output only — raw HTML never passes through
            'allow_unsafe_links' => false,
        ]);

        foreach ($math as $token => $latex) {
            $replacement = $mathAsImages
                ? self::mathImg($latex)
                : '<span class="math-tex" data-latex="'.e($latex).'">'.e($latex).'</span>';
            $html = str_replace($token, $replacement, $html);
        }

        // A block on its own line came back as a paragraph; a <pre> may not sit in one.
        $html = preg_replace_callback('#<p>%%CODE(\d+)%%</p>|%%CODE(\d+)%%#', function (array $m) use ($code): string {
            $slot = $code[(int) ($m[1] !== '' ? $m[1] : $m[2])] ?? null;

            return $slot === null ? '' : ($slot['block'] ? CodeMarkup::block($slot['code'], $slot['lang']) : CodeMarkup::inline($slot['code']));
        }, $html) ?? $html;

        return $html;
    }

    /**
     * Editor HTML, as opposed to markup. Code is set aside first: a question
     * about HTML has "<p>" in its code and is still markup.
     */
    public static function looksLikeHtml(string $content): bool
    {
        return (bool) preg_match('/<(strong|b|em|i|sup|sub|br|span|p|pre|code)\b|<img\b[^>]*data-picture=/i', CodeMarkup::without($content));
    }

    /** Turn editor HTML into export HTML: equation nodes -> images, safe inline tags only. */
    private static function htmlToExport(string $html, ?string $codeLang): string
    {
        // The editor's code: <pre><code class="language-python"> blocks and
        // inline <code>, both holding escaped text. Set aside as placeholders,
        // rendered after the tags are filtered.
        $code = [];
        $html = preg_replace_callback(
            '#<pre[^>]*>\s*(?:<code([^>]*)>)?(.*?)(?:</code>)?\s*</pre>|<code[^>]*>(.*?)</code>#s',
            function (array $m) use (&$code, $codeLang): string {
                $block = ! array_key_exists(3, $m);
                $raw = html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', "\n", $block ? $m[2] : $m[3]) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                preg_match('/language-([A-Za-z0-9_+#-]+)/', $m[1] ?? '', $lang);
                $code[] = $block ? CodeMarkup::block($raw, $lang[1] ?? null) : CodeMarkup::inline($raw, $codeLang);

                return '%%CODE'.(count($code) - 1).'%%';
            },
            $html,
        ) ?? $html;

        // Pictures in the text: only ours (named by their hash) are kept, set aside and embedded
        // after the tags are filtered; any other <img> — an outside address, a handler — is dropped.
        $pictures = [];
        $html = preg_replace_callback('/<img\b[^>]*>/i', function (array $m) use (&$pictures): string {
            if (preg_match('/\bdata-picture="([^"]+)"/', $m[0], $file) !== 1 || ! FigurePictures::validName($file[1])) {
                return '';
            }
            preg_match('/\bwidth="(\d+)"/', $m[0], $width);
            preg_match('/\balt="([^"]*)"/', $m[0], $alt);
            $pictures[] = self::pictureImg($file[1], (int) ($width[1] ?? 0), html_entity_decode($alt[1] ?? '', ENT_QUOTES, 'UTF-8'));

            return '%%PIC'.(count($pictures) - 1).'%%';
        }, $html) ?? $html;

        $html = preg_replace_callback(
            '/<span[^>]*\bdata-latex="([^"]*)"[^>]*>.*?<\/span>/s',
            fn (array $m): string => self::mathImg(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')),
            $html,
        ) ?? $html;

        // Editor wraps content in <p>; render it INLINE so "1. <prompt>" stays on one
        // line (a block <p> would push the prompt under the number). Keep breaks between
        // multiple paragraphs.
        $html = preg_replace('#</p>\s*<p[^>]*>#i', '<br>', $html) ?? $html;
        $html = preg_replace('#</?p[^>]*>#i', '', $html) ?? $html;

        $html = strip_tags(
            $html,
            '<strong><b><em><i><u><s><strike><sup><sub><br><img>'
                .'<ul><ol><li><blockquote><a><table><thead><tbody><tr><td><th><hr>',
        );
        // Closed the XHTML way: Word's HTML reader parses XML, and one bare <br> (the editor's own,
        // or the one a new paragraph became above) cost the question all its formatting, formulas
        // and pictures in Word — it fell back to plain text.
        $html = preg_replace('#<(br|hr)\b[^>]*?/?>#i', '<$1 />', $html) ?? $html;
        // The editor's tables ruled like the markup's (toHtml): Word draws a table without a border attribute as bare text in columns.
        $html = preg_replace(
            ['#<table\b[^>]*>#i', '#<(td|th)\b[^>]*>#i'],
            ['<table border="1" style="border-collapse: collapse; margin: 4px 0;">', '<$1 style="border: 1px solid #555; padding: 3px 8px;">'],
            $html,
        ) ?? $html;

        $html = preg_replace_callback('/%%PIC(\d+)%%/', fn (array $m): string => $pictures[(int) $m[1]] ?? '', $html) ?? $html;
        $html = self::tidyBreaks($html);

        return preg_replace_callback('/%%CODE(\d+)%%/', fn (array $m): string => $code[(int) $m[1]] ?? '', $html) ?? $html;
    }

    /**
     * The breaks a picture brings, not doubled where it meets a line end
     * already there, and none after one that closes the text (one that opens
     * it keeps its break: the question's number stands above it). A teacher's
     * own blank lines elsewhere stay.
     */
    private static function tidyBreaks(string $html): string
    {
        $img = '<img [^>]*src="data:image/[^>]*/>';

        return preg_replace([
            '#(?:<br\s*/?>\s*)+(<br />'.$img.')#i',
            '#('.$img.'<br />)(?:\s*<br\s*/?>)+#i',
            '#('.$img.')<br />\s*$#i',
        ], ['$1', '$1', '$1'], $html) ?? $html;
    }

    /**
     * One of our pictures, embedded (PDF and Word take no outside address), at
     * the width the teacher chose — at most a column's width — and in proportion,
     * on a line of its own.
     */
    private static function pictureImg(string $file, int $width, string $alt): string
    {
        $bytes = FigurePictures::bytes($file);
        $size = $bytes !== null ? @getimagesizefromstring($bytes) : false;
        if ($bytes === null || $size === false) {
            return '';
        }
        [$w, $h] = [max(1, (int) $size[0]), max(1, (int) $size[1])];
        $width = min($width > 0 ? $width : 280, 440, $w);
        $height = (int) round($h * $width / $w);
        $mime = str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg';

        // On a line of its own: PDF engines lay a tall picture inside a line of text over the words around it.
        return '<br />'.'<img width="'.$width.'" height="'.$height.'" style="width:'.$width.'px;height:'.$height.'px"'
            .' alt="'.htmlspecialchars($alt, ENT_QUOTES, 'UTF-8').'" src="data:'.$mime.';base64,'.base64_encode($bytes).'" />'.'<br />';
    }

    /** One formula as an export image (or readable text) — see MathImages. */
    private static function mathImg(string $latex): string
    {
        return MathImages::img($latex);
    }

    /**
     * Every LaTeX formula in a stored field, exactly as render() will later
     * ask for it — so an export can prefetch them all at once.
     *
     * @return list<string>
     */
    public static function latexIn(?string $content): array
    {
        $content = (string) $content;
        if ($content === '') {
            return [];
        }
        if (self::looksLikeHtml($content)) {
            preg_match_all('/<span[^>]*\bdata-latex="([^"]*)"[^>]*>/s', $content, $m);

            return array_map(fn (string $l) => html_entity_decode($l, ENT_QUOTES, 'UTF-8'), $m[1]);
        }
        preg_match_all('/\$(.+?)\$/s', self::normalizeMarkup(CodeMarkup::without(CodeMarkup::unwrap($content))), $m);

        return $m[1];
    }

    /**
     * Every formula in a markdown material, as markdownToHtml() will render it.
     *
     * @return list<string>
     */
    public static function latexInMarkdown(?string $markdown): array
    {
        preg_match_all('/\$([^$\n]+)\$/', self::normalizeMarkup(CodeMarkup::without(CodeMarkup::unwrap((string) $markdown))), $m);

        return $m[1];
    }
}
