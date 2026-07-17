<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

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

    /** @var array<string, string> per-request cache of rendered <img> tags (dedupes repeats) */
    private static array $imgCache = [];

    /**
     * Render one LaTeX snippet to an <img> for the PDF. We fetch the formula at a
     * HIGH dpi for crispness, then display it at 1/3 size — so the image has 3×
     * the pixel density of its on-page size and stays sharp when printed/zoomed.
     * The white padding CodeCogs adds is trimmed (with GD) so the image bottom is
     * the actual ink and it sits on the text baseline; very tall formulas are
     * capped so they can't overlap the line above. Falls back to the remote URL.
     */
    private static function mathImg(string $latex): string
    {
        if (isset(self::$imgCache[$latex])) {
            return self::$imgCache[$latex];
        }

        $renderDpi = 300;
        $displayDpi = 100;
        $maxHeightPx = 22.0; // ~1.6x the body text — keeps tall formulas off the line above
        $alt = htmlspecialchars($latex, ENT_QUOTES, 'UTF-8');

        try {
            $response = Http::connectTimeout(5)->timeout(8)->get(self::mathUrl($latex, $renderDpi));
            if ($response->successful()) {
                $rendered = self::trimAndSize($response->body(), $renderDpi, $displayDpi, $maxHeightPx);
                if ($rendered !== null) {
                    [$png, $w, $h] = $rendered;

                    return self::$imgCache[$latex] = '<img class="math" style="width:'.$w.'px;height:'.$h
                        .'px;vertical-align:-0.7em" alt="'.$alt.'" src="data:image/png;base64,'
                        .base64_encode($png).'" />';
                }
            }
        } catch (\Throwable) {
            // fall through to the remote URL below
        }

        return self::$imgCache[$latex] = '<img class="math" alt="'.$alt.'" src="'
            .htmlspecialchars(self::mathUrl($latex, $displayDpi), ENT_QUOTES, 'UTF-8').'" />';
    }

    /**
     * Trim the white border from a CodeCogs PNG and compute its on-page size.
     *
     * @return array{string, float, float}|null [png bytes, width px, height px]
     */
    private static function trimAndSize(string $bytes, int $renderDpi, int $displayDpi, float $maxHeightPx): ?array
    {
        $im = @imagecreatefromstring($bytes);
        if ($im === false) {
            return null;
        }
        if (! imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }

        $cropped = @imagecropauto($im, IMG_CROP_THRESHOLD, 0.5, imagecolorallocate($im, 255, 255, 255));
        if ($cropped !== false) {
            imagedestroy($im);
            $im = $cropped;
        }

        $pw = imagesx($im);
        $ph = imagesy($im);
        if ($pw < 1 || $ph < 1) {
            imagedestroy($im);

            return null;
        }

        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        $w = $pw * $displayDpi / $renderDpi;
        $h = $ph * $displayDpi / $renderDpi;
        if ($h > $maxHeightPx) {
            $w *= $maxHeightPx / $h;
            $h = $maxHeightPx;
        }

        return [$png, round($w, 1), round($h, 1)];
    }

    private static function mathUrl(string $latex, int $dpi): string
    {
        $base = (string) config('services.math.render_url', 'https://latex.codecogs.com/png.image?');

        return $base.rawurlencode('\inline\dpi{'.$dpi.'}\bg{white} '.$latex);
    }
}
