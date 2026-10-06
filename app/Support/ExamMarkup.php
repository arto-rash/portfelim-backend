<?php

namespace App\Support;


/**
 * Renders the lightweight exam markup teachers type (and the AI emits) into HTML.
 *
 * Supported syntax (everything else is treated as plain text and escaped):
 *   ^{...}   superscript   e.g.  x^{2}        -> x<sup>2</sup>
 *   _{...}   subscript     e.g.  H_{2}O       -> H<sub>2</sub>O
 *   $...$    LaTeX math     e.g.  $\frac12$    -> <img src="<renderer>">
 *
 * Sup/sub render fully offline. Only $...$ equations become images, through
 * MathImages (cached, prefetched in parallel by the exports).
 *
 * The web frontend mirrors this in lib/examMarkup.ts (KaTeX for the $...$ part).
 */
class ExamMarkup
{
    public static function toHtml(string $source): string
    {
        if ($source === '') {
            return '';
        }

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

        return $text;
    }

    public static function hasMath(string $source): bool
    {
        return (bool) preg_match('/\$(.+?)\$/s', self::normalizeMarkup($source));
    }

    /** Remove markdown code fences (```lang … ```) the model occasionally wraps content in. */
    public static function stripCodeFences(string $source): string
    {
        $source = preg_replace('/```[a-zA-Z0-9]*\n?/', '', $source) ?? $source;

        return trim(str_replace('```', '', $source));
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
     * strips code fences + stray backticks and rewrites \[ \], \( \) and $$ $$ to $ $.
     */
    public static function normalizeMarkup(string $source): string
    {
        $source = self::fixMathControlChars($source);
        $source = self::stripCodeFences($source);
        $source = str_replace('`', '', $source);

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
     */
    public static function render(string $content): string
    {
        return self::looksLikeHtml($content)
            ? self::htmlToExport($content)
            : self::toHtml($content);
    }

    /**
     * Markdown (AI materials) -> HTML. Math in $...$ is protected from the
     * markdown parser (underscores would become emphasis), then rendered as
     * embedded images ($mathAsImages, for PDF/DOCX) or KaTeX-ready spans
     * (for the web app).
     */
    public static function markdownToHtml(string $markdown, bool $mathAsImages = false): string
    {
        $markdown = self::normalizeMarkup(self::stripCodeFences($markdown));

        $math = [];
        $markdown = preg_replace_callback('/\$([^$\n]+)\$/', function (array $m) use (&$math): string {
            $token = '%%MATH'.count($math).'%%';
            $math[$token] = $m[1];

            return $token;
        }, $markdown) ?? $markdown;

        $html = (string) \Illuminate\Support\Str::markdown($markdown, [
            'html_input' => 'strip', // AI output only — raw HTML never passes through
            'allow_unsafe_links' => false,
        ]);

        foreach ($math as $token => $latex) {
            $replacement = $mathAsImages
                ? self::mathImg($latex)
                : '<span class="math-tex" data-latex="'.e($latex).'">'.e($latex).'</span>';
            $html = str_replace($token, $replacement, $html);
        }

        return $html;
    }

    private static function looksLikeHtml(string $content): bool
    {
        return (bool) preg_match('/<(strong|b|em|i|sup|sub|br|span|p)\b/i', $content);
    }

    /** Turn editor HTML into export HTML: equation nodes -> images, safe inline tags only. */
    private static function htmlToExport(string $html): string
    {
        $html = self::stripCodeFences($html);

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

        return strip_tags(
            $html,
            '<strong><b><em><i><u><s><strike><code><pre><sup><sub><br><img>'
                .'<ul><ol><li><blockquote><a><table><thead><tbody><tr><td><th><hr>',
        );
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
            preg_match_all('/<span[^>]*\bdata-latex="([^"]*)"[^>]*>/s', self::stripCodeFences($content), $m);

            return array_map(fn (string $l) => html_entity_decode($l, ENT_QUOTES, 'UTF-8'), $m[1]);
        }
        preg_match_all('/\$(.+?)\$/s', self::normalizeMarkup($content), $m);

        return $m[1];
    }

    /**
     * Every formula in a markdown material, as markdownToHtml() will render it.
     *
     * @return list<string>
     */
    public static function latexInMarkdown(?string $markdown): array
    {
        preg_match_all('/\$([^$\n]+)\$/', self::normalizeMarkup(self::stripCodeFences((string) $markdown)), $m);

        return $m[1];
    }
}
