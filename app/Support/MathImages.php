<?php

namespace App\Support;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * LaTeX formulas as images for the PDF and Word exports.
 *
 * The renderer is remote (config services.math.render_url, CodeCogs by
 * default), and that used to make exports slow: every formula was fetched one
 * after another on every download, so a 25-question exam spent ~14 s of its
 * ~14.3 s waiting on 42 sequential requests, and over a minute on a day the
 * renderer answered slowly. Three things fix that:
 *
 *  - A permanent cache on the persistent storage disk. A formula is fetched
 *    once, ever; the same √25 in any exam, variant, format or download after
 *    that costs a file read.
 *  - prefetch(): an export collects all of its formulas first and fetches the
 *    missing ones in parallel (a few at a time, one retry for failures).
 *  - A failed formula falls back to its LaTeX as plain text — never to a
 *    remote <img src>, which made dompdf / PhpWord fetch it again themselves,
 *    one by one, with no timeout of ours.
 *
 * Exams and materials are also warmed in the background as soon as they are
 * written (WarmMathImages), so the first download is usually instant too.
 */
final class MathImages
{
    /** Bump when the rendering below changes, to retire every cached image. */
    private const VERSION = 'v2';

    private const RENDER_DPI = 300;

    private const DISPLAY_DPI = 100;

    /**
     * The tallest a formula is shown: a system, a matrix or an integral with
     * limits at its own size. (It was 22 px, about one line, which shrank
     * every two-storey formula to an unreadable third of its size.)
     */
    private const MAX_HEIGHT_PX = 64.0;

    /** A matrix keeps its own size up to this (5×5 is about 113 px): shrunk to 64 px a 4×4 was hard to read. */
    private const MAX_MATRIX_HEIGHT_PX = 130.0;

    /** The widest: less than a column (PDF ~700 px, Word ~600 px) after "A. " and an indent. */
    public const MAX_WIDTH_PX = 540.0;

    /** Taller than this a formula reaches below the line (a fraction, a system, (0; 0)): it is centred on the maths axis. */
    private const TALL_PX = 17.0;

    /** The maths axis (a fraction's bar, the middle of =) above the baseline. */
    private const AXIS_PX = 4.5;

    /** A line of body text: 1.8 x 13.5 px. dompdf puts its baseline at 0.8 of a line's height. */
    private const LINE_PX = 24.3;

    /** How far a formula may hang below its line into the next one ... */
    private const BLEED_PX = 3.0;

    /** ... whose top this much is kept clear of any formula. */
    private const CLEAR_PX = 4.0;

    /**
     * The most a formula is lowered below the baseline. dompdf keeps little
     * room under a line, so a system or matrix centred on the axis hung into
     * the next line's words; a fraction still sits centred, a taller formula
     * stands on the line.
     */
    private const MAX_DEPTH_PX = 5.0;

    /** Air on each side, so a comma or the next formula doesn't touch it. */
    private const SIDE_PX = 2.0;

    /** The body text the sizes are made for (PDF 13.5 px): images are sized in em, so a formula in smaller print is smaller too. */
    private const TEXT_PX = 13.5;

    private const CONCURRENCY = 8;

    private const DIR = 'math-cache';

    /** @var array<string, array{0: string, 1: float, 2: float}|false> per-process: key => [png, w, h], false = failed */
    private static array $memory = [];

    /**
     * Make sure every formula in $latex is cached, fetching the missing ones
     * in parallel. Safe to call with duplicates and with formulas already
     * cached; does nothing when there is nothing to fetch.
     *
     * @param  iterable<string>  $latex
     */
    public static function prefetch(iterable $latex, bool $withPieces = true): void
    {
        $latex = is_array($latex) ? $latex : iterator_to_array($latex, false);
        $enabled = (bool) config('services.math.enabled', true);
        $missing = [];
        foreach ($latex as $formula) {
            $formula = trim((string) $formula);
            if ($formula === '') {
                continue;
            }
            $key = self::key($formula);
            if (! isset($missing[$key]) && ! isset(self::$memory[$key]) && ! self::loadFromDisk($key)) {
                $missing[$key] = $formula;
            }
        }

        // One retry round: a renderer hiccup on a single formula shouldn't
        // cost that formula its image.
        for ($round = 0; $enabled && $round < 2 && $missing !== []; $round++) {
            $missing = self::fetchBatch($missing);
        }

        foreach (array_keys($missing) as $key) {
            self::$memory[$key] = false; // gave up: render as text, don't retry within this export
        }

        // A formula wider than a line is printed in pieces (img()): those are fetched now too.
        if ($withPieces) {
            $pieces = [];
            foreach ($latex as $formula) {
                $image = self::$memory[self::key(trim((string) $formula))] ?? false;
                if ($image && $image[1] > self::MAX_WIDTH_PX) {
                    array_push($pieces, ...self::pieces(trim((string) $formula), $image[1]));
                }
            }
            if ($pieces !== []) {
                self::prefetch($pieces, false);
            }
        }
    }

    /**
     * The <img> for a formula, or its LaTeX as text when it can't be rendered.
     * One wider than a line comes as a few images, cut where a line of maths
     * may break (before an = or a +), so it wraps instead of running off the page.
     */
    public static function img(string $latex): string
    {
        $latex = trim($latex);
        $alt = htmlspecialchars($latex, ENT_QUOTES, 'UTF-8');
        $image = self::get($latex);

        if ($image === null) {
            return '<span class="math-fallback" style="font-family: \'DejaVu Sans Mono\', monospace">'.$alt.'</span>';
        }

        if ($image[1] > self::MAX_WIDTH_PX && count($pieces = self::pieces($latex, $image[1])) > 1) {
            $tags = [];
            foreach ($pieces as $piece) {
                $part = self::get($piece);
                if ($part === null) {
                    $tags = [];
                    break;
                }
                $tags[] = self::tag($part, $piece);
            }
            if ($tags !== []) {
                return implode(' ', $tags);
            }
        }

        return self::tag($image, $latex);
    }

    /**
     * One image, fitted within MAX_HEIGHT_PX x MAX_WIDTH_PX. The size is
     * given twice: in em for the PDF (a formula in a smaller explanation is
     * smaller too) and as width/height attributes, in px, for Word, which
     * reads only those and otherwise shows the 300-dpi image three times too
     * large.
     *
     * Placed for dompdf, which puts a line's text baseline at 0.8 of the
     * line's height and an image's bottom (margins included) on it: a
     * negative bottom margin lowers the formula by its depth below the
     * baseline, and a tall one gets a top margin that makes its line tall
     * enough to hold it — the line above is never drawn over. (The old fixed
     * -0.7em offset laid tall formulas over the line above.) The depth is a
     * guess, the renderer giving none: a flat formula (x², AB = 5) sits on
     * the baseline, a taller one is centred on the maths axis like a
     * fraction, a system or a matrix.
     *
     * @param  array{0: string, 1: float, 2: float}  $image
     */
    private static function tag(array $image, string $latex): string
    {
        [$png, $w, $h] = $image;
        $tallest = preg_match('/\\\\begin\{(?:[pbvBV]?matrix|array)\}/', $latex) ? self::MAX_MATRIX_HEIGHT_PX : self::MAX_HEIGHT_PX;
        $scale = min(1.0, $tallest / $h, self::MAX_WIDTH_PX / $w);
        $w = round($w * $scale, 1);
        $h = round($h * $scale, 1);

        // Lowered by its depth, but no further than its line can hold: what hangs below the
        // line's own bottom (0.2 of its height) may reach only BLEED_PX into the next line, whose
        // top CLEAR_PX is kept empty — a top margin makes a tall formula's line tall enough for that.
        $depth = $h > self::TALL_PX ? min($h / 2 - self::AXIS_PX, self::MAX_DEPTH_PX) : 0.0;
        for (; ; $depth = max(0.0, $depth - 0.5)) {
            $above = $h - $depth;
            $line = max(self::LINE_PX, ($above + self::CLEAR_PX) / 0.8);
            $top = $line > self::LINE_PX ? $line - $above : 0.0;
            if ($depth - 0.2 * $line <= self::BLEED_PX || $depth <= 0.0) {
                break;
            }
        }
        $em = fn (float $px): string => $px > 0 ? rtrim(rtrim(number_format($px / self::TEXT_PX, 3, '.', ''), '0'), '.').'em' : '0';

        return '<img class="math" width="'.$w.'" height="'.$h.'" style="width:'.$em($w).';height:'.$em($h)
            .';vertical-align:baseline;margin-top:'.$em($top).';margin-bottom:'.($depth > 0 ? '-'.$em($depth) : '0')
            .';margin-left:'.$em(self::SIDE_PX).';margin-right:'.$em(self::SIDE_PX).'"'
            .' alt="'.htmlspecialchars($latex, ENT_QUOTES, 'UTF-8').'" src="data:image/png;base64,'.base64_encode($png).'" />';
    }

    /**
     * A formula $width px wide cut into runs that each fit a line: at the
     * relations (=, <, ≤…) outside any group, and where a run is still too
     * long at its + and − too; each cut keeps its sign at the start of the
     * next run, as a typeset line break does. Groups ({…}, (…), \left…\right,
     * environments) are never cut. Run widths are judged by their share of
     * the source. One run: the formula cannot be cut, and is shown smaller.
     *
     * @return list<string>
     */
    public static function pieces(string $latex, float $width): array
    {
        $relations = ['=', '<', '>', '\\le', '\\leq', '\\ge', '\\geq', '\\ne', '\\neq', '\\approx', '\\equiv', '\\sim', '\\to', '\\Rightarrow', '\\Leftrightarrow', '\\iff', '\\leqslant', '\\geqslant'];
        $cuts = ['rel' => [], 'op' => []];
        $depth = 0;
        $len = strlen($latex);
        $prev = '';
        for ($i = 0; $i < $len; $i++) {
            $c = $latex[$i];
            if ($c === '\\') {
                preg_match('/\\\\([A-Za-z]+|.)/A', $latex, $m, 0, $i);
                $cmd = '\\'.($m[1] ?? '');
                if (in_array($cmd, ['\\left', '\\begin'], true)) {
                    $depth++;
                } elseif (in_array($cmd, ['\\right', '\\end'], true)) {
                    $depth = max(0, $depth - 1);
                } elseif ($depth === 0 && in_array($cmd, $relations, true) && $prev !== '') {
                    $cuts['rel'][] = $i;
                }
                // \left( and \right) carry their bracket: it is no group of its own.
                $i += strlen($cmd) - 1 + (in_array($cmd, ['\\left', '\\right'], true) && $i + strlen($cmd) < $len && $latex[$i + strlen($cmd)] !== '\\' ? 1 : 0);
                $prev = $cmd;

                continue;
            }
            if (str_contains('{([', $c)) {
                $depth++;
            } elseif (str_contains('})]', $c)) {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && $prev !== '' && ! ctype_space($c)) {
                // Not right after another sign or an opening: x = -2 stays whole.
                $afterSign = in_array($prev, ['=', '<', '>', '+', '-', '^', '_', ','], true) || in_array($prev, $relations, true);
                if (! $afterSign && str_contains('=<>', $c)) {
                    $cuts['rel'][] = $i;
                } elseif (! $afterSign && str_contains('+-', $c)) {
                    $cuts['op'][] = $i;
                }
            }
            if (! ctype_space($c)) {
                $prev = $c;
            }
        }

        $cut = function (string $text, int $offset, array $at): array {
            $runs = [];
            $from = 0;
            foreach ($at as $pos) {
                $pos -= $offset;
                if ($pos > $from && $pos < strlen($text)) {
                    $runs[] = [substr($text, $from, $pos - $from), $offset + $from];
                    $from = $pos;
                }
            }
            $runs[] = [substr($text, $from), $offset + $from];

            return $runs;
        };
        $perChar = $width / max(1, $len);
        $fits = fn (string $run): bool => strlen($run) * $perChar <= self::MAX_WIDTH_PX * 0.85;

        // At the relations; a run still too long, at its signs.
        $runs = [];
        foreach ($cut($latex, 0, $cuts['rel']) as [$run, $offset]) {
            if ($fits($run)) {
                $runs[] = $run;

                continue;
            }
            $inside = array_values(array_filter($cuts['op'], fn (int $p): bool => $p > $offset && $p < $offset + strlen($run)));
            foreach ($cut($run, $offset, $inside) as [$part]) {
                $runs[] = $part;
            }
        }

        // Then as few runs as fit: neighbours joined while they still fit a line.
        $lines = [];
        foreach ($runs as $run) {
            $last = array_key_last($lines);
            if ($last !== null && $fits($lines[$last].$run)) {
                $lines[$last] .= $run;
            } else {
                $lines[] = $run;
            }
        }

        return array_values(array_filter(array_map('trim', $lines), fn (string $l): bool => $l !== ''));
    }

    /**
     * The cached image for a formula, fetching it on the spot if no prefetch
     * ran (a stray call site keeps working, just without the parallelism).
     *
     * @return array{0: string, 1: float, 2: float}|null
     */
    public static function get(string $latex): ?array
    {
        $key = self::key($latex);
        if (! array_key_exists($key, self::$memory) && ! self::loadFromDisk($key)) {
            self::prefetch([$latex]);
        }

        return self::$memory[$key] ?: null;
    }

    /** Forget the per-process copies (tests; long-running workers between jobs). */
    public static function flushMemory(): void
    {
        self::$memory = [];
    }

    private static function key(string $latex): string
    {
        // By what the renderer is sent: a formula forRenderer() leaves alone keeps its cached image.
        return sha1(self::VERSION.'|'.self::RENDER_DPI.'|'.self::forRenderer(trim($latex)));
    }

    /**
     * The formula as the renderer draws it right. CodeCogs sets \mathrm{…}
     * in italic as soon as it holds a subscript or superscript — every
     * chemical formula, \mathrm{H_2SO_4}, came out H₂SO₄ in italics — so
     * the upright letters are given their own \mathrm and the indices
     * stand outside: \mathrm{H}_2\mathrm{SO}_4. The same for {\rm …}.
     */
    public static function forRenderer(string $latex): string
    {
        // Chemistry (\ce{…}) as plain LaTeX: the renderer is not trusted to know mhchem.
        $latex = ChemLatex::expand($latex);
        if (! str_contains($latex, '\\mathrm{') && ! str_contains($latex, '{\\rm ')) {
            return $latex;
        }

        $out = '';
        $len = strlen($latex);
        for ($i = 0; $i < $len; $i++) {
            $mathrm = substr_compare($latex, '\\mathrm{', $i, 8) === 0;
            $rm = ! $mathrm && substr_compare($latex, '{\\rm ', $i, 5) === 0;
            if (! $mathrm && ! $rm) {
                $out .= $latex[$i];

                continue;
            }
            // The group's content, to its matching brace.
            $start = $i + ($mathrm ? 8 : 5);
            $depth = 1;
            for ($j = $start; $j < $len && $depth > 0; $j++) {
                $depth += $latex[$j] === '{' ? 1 : ($latex[$j] === '}' ? -1 : 0);
            }
            if ($depth > 0) {
                $out .= substr($latex, $i);
                break;
            }
            $body = substr($latex, $start, $j - 1 - $start);
            if (! preg_match('/[_^]/', $body)) {
                $out .= substr($latex, $i, $j - $i);
            } else {
                // Letters and digits upright; indices, commands and signs as they were.
                $out .= preg_replace_callback(
                    '/[_^](?:\{[^{}]*\}|\\\\[A-Za-z]+|.)|\\\\[A-Za-z]+|([A-Za-z0-9.]+)/',
                    fn (array $m): string => ($m[1] ?? '') !== '' ? '\\mathrm{'.$m[1].'}' : $m[0],
                    $body,
                ) ?? $body;
            }
            $i = $j - 1;
        }

        return $out;
    }

    private static function path(string $key): string
    {
        return self::DIR.'/'.substr($key, 0, 2).'/'.$key.'.png';
    }

    private static function loadFromDisk(string $key): bool
    {
        try {
            $disk = Storage::disk('local');
            if (! $disk->exists(self::path($key))) {
                return false;
            }
            $sized = self::size((string) $disk->get(self::path($key)));
        } catch (Throwable) {
            return false;
        }
        if ($sized === null) {
            return false;
        }
        self::$memory[$key] = $sized;

        return true;
    }

    /**
     * Fetch a batch in parallel, CONCURRENCY at a time. Returns what is still
     * missing afterwards.
     *
     * @param  array<string, string>  $formulas  key => latex
     * @return array<string, string>
     */
    private static function fetchBatch(array $formulas): array
    {
        $failed = [];
        foreach (array_chunk($formulas, self::CONCURRENCY, true) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn (string $key) => $pool->as($key)->connectTimeout(4)->timeout(8)->get(self::url($chunk[$key])),
                    array_keys($chunk),
                ));
            } catch (Throwable) {
                $failed += $chunk;

                continue;
            }

            foreach ($chunk as $key => $latex) {
                $response = $responses[$key] ?? null;
                $trimmed = null;
                if ($response instanceof Response && $response->successful()) {
                    $trimmed = self::trim($response->body());
                }
                if ($trimmed === null) {
                    $failed[$key] = $latex;

                    continue;
                }
                try {
                    Storage::disk('local')->put(self::path($key), $trimmed);
                } catch (Throwable) {
                    // A full or read-only disk only costs the cache, not the export.
                }
                self::$memory[$key] = self::size($trimmed);
            }
        }

        return $failed;
    }

    /** Crop the renderer's white border so the image bottom is the ink, on the baseline. */
    private static function trim(string $bytes): ?string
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
        if (imagesx($im) < 1 || imagesy($im) < 1) {
            imagedestroy($im);

            return null;
        }
        ob_start();
        imagepng($im);
        imagedestroy($im);

        $png = (string) ob_get_clean();

        return self::compact($png) ?? $png;
    }

    /**
     * The same image as an 8-bit greyscale palette PNG, when it is one.
     *
     * The renderer draws black ink with grey antialiasing on white, but sends
     * it as 24-bit colour: three identical bytes per pixel. When every pixel
     * really is grey (r = g = b) and opaque, a 256-grey palette holds each
     * value exactly — the pixels are untouched, the file is about a third.
     * Anything with colour or transparency is returned as it was (null).
     */
    public static function compact(string $png): ?string
    {
        $im = @imagecreatefromstring($png);
        if ($im === false) {
            return null;
        }
        if (! imageistruecolor($im)) {
            imagedestroy($im);

            return null;
        }

        $w = imagesx($im);
        $h = imagesy($im);
        $grey = imagecreate($w, $h);
        for ($v = 0; $v < 256; $v++) {
            imagecolorallocate($grey, $v, $v, $v); // palette index == grey value
        }

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                $r = ($c >> 16) & 0xFF;
                if ($r !== (($c >> 8) & 0xFF) || $r !== ($c & 0xFF) || ($c >> 24) & 0x7F) {
                    imagedestroy($im);
                    imagedestroy($grey);

                    return null;
                }
                imagesetpixel($grey, $x, $y, $r);
            }
        }
        imagedestroy($im);

        ob_start();
        imagepng($grey, null, 9);
        imagedestroy($grey);
        $out = (string) ob_get_clean();

        return strlen($out) < strlen($png) ? $out : null;
    }

    /**
     * Natural on-page size: rendered at RENDER_DPI, shown at DISPLAY_DPI, so
     * the image has 3x the pixel density of its printed size (tag() fits it).
     *
     * @return array{0: string, 1: float, 2: float}|null
     */
    private static function size(string $png): ?array
    {
        $info = @getimagesizefromstring($png);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }
        $w = $info[0] * self::DISPLAY_DPI / self::RENDER_DPI;
        $h = $info[1] * self::DISPLAY_DPI / self::RENDER_DPI;

        return [$png, round($w, 1), round($h, 1)];
    }

    private static function url(string $latex): string
    {
        $base = (string) config('services.math.render_url', 'https://latex.codecogs.com/png.image?');

        return $base.rawurlencode('\inline\dpi{'.self::RENDER_DPI.'}\bg{white} '.self::forRenderer($latex));
    }
}
