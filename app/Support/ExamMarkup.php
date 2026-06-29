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
 * Sup/sub render fully offline. Only $...$ equations use the external math
 * renderer (config services.math.render_url, default CodeCogs) — swap it for a
 * self-hosted renderer later without touching anything else.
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
        $text = preg_replace_callback('/\x00M(\d+)\x00/', function (array $m) use ($math): string {
            $latex = $math[(int) $m[1]] ?? '';

            return '<img class="math" alt="'.htmlspecialchars($latex, ENT_QUOTES, 'UTF-8').'" src="'
                .htmlspecialchars(self::mathUrl($latex), ENT_QUOTES, 'UTF-8').'" />';
        }, $text) ?? $text;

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
     * Normalize the many ways the model writes math into our canonical $...$ form:
     * strips code fences + stray backticks and rewrites \[ \], \( \) and $$ $$ to $ $.
     */
    public static function normalizeMarkup(string $source): string
    {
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
            function (array $m): string {
                $latex = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');

                return '<img class="math" alt="'.htmlspecialchars($latex, ENT_QUOTES, 'UTF-8').'" src="'
                    .htmlspecialchars(self::mathUrl($latex), ENT_QUOTES, 'UTF-8').'" />';
            },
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

    private static function mathUrl(string $latex): string
    {
        // Inline (text) style so fractions/sums stay compact; dpi tuned so the
        // formula's natural size matches the ~13.5px body text (no forced height,
        // which used to squash tall formulas and balloon simple ones).
        $base = (string) config('services.math.render_url', 'https://latex.codecogs.com/png.image?');

        return $base.rawurlencode('\inline\dpi{100}\bg{white} '.$latex);
    }
}
