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
    private const VERSION = 'v1';

    private const RENDER_DPI = 300;

    private const DISPLAY_DPI = 100;

    /** ~1.6x the body text: keeps tall formulas off the line above. */
    private const MAX_HEIGHT_PX = 22.0;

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
    public static function prefetch(iterable $latex): void
    {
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
    }

    /** The <img> for a formula, or its LaTeX as text when it can't be rendered. */
    public static function img(string $latex): string
    {
        $latex = trim($latex);
        $alt = htmlspecialchars($latex, ENT_QUOTES, 'UTF-8');
        $image = self::get($latex);

        if ($image === null) {
            return '<span class="math-fallback" style="font-family: \'DejaVu Sans Mono\', monospace">'.$alt.'</span>';
        }

        [$png, $w, $h] = $image;

        return '<img class="math" style="width:'.$w.'px;height:'.$h.'px;vertical-align:-0.7em" alt="'.$alt
            .'" src="data:image/png;base64,'.base64_encode($png).'" />';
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
        return sha1(self::VERSION.'|'.self::RENDER_DPI.'|'.trim($latex));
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
     * On-page size: rendered at RENDER_DPI, shown at DISPLAY_DPI, so the image
     * has 3x the pixel density of its printed size; tall formulas are capped.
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
        if ($h > self::MAX_HEIGHT_PX) {
            $w *= self::MAX_HEIGHT_PX / $h;
            $h = self::MAX_HEIGHT_PX;
        }

        return [$png, round($w, 1), round($h, 1)];
    }

    private static function url(string $latex): string
    {
        $base = (string) config('services.math.render_url', 'https://latex.codecogs.com/png.image?');

        return $base.rawurlencode('\inline\dpi{'.self::RENDER_DPI.'}\bg{white} '.$latex);
    }
}
