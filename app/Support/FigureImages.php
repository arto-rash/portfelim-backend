<?php

namespace App\Support;

use App\Services\FigurePictures;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Figures as images for the PDF and Word exports — MathImages' pattern.
 *
 * The frontend owns the renderer (lib/figures); its /api/figure route turns a
 * spec into a PNG with the same code that draws it on screen, so paper shows
 * what the teacher saw. PNGs are cached on disk by the spec's hash, fetched in
 * parallel before an export, and embedded as data URIs (dompdf runs with
 * remote fetching off; PhpWord reads data-URI PNGs).
 *
 * A figure that cannot be fetched is left out of the export, never a broken
 * image. A figure the renderer rejects (422) is reported by invalid(), which
 * generation uses to drop it rather than save it.
 */
final class FigureImages
{
    /** Bump to re-render every cached figure (e.g. after a renderer change). */
    private const VERSION = 'v3';

    private const CONCURRENCY = 6;

    private const DIR = 'figure-cache';

    /** Width on the page: about 10.5 cm, readable ticks without crowding the questions. */
    private const DISPLAY_WIDTH = 400;

    /** @var array<string, array{0: string, 1: int, 2: int}|false> */
    private static array $memory = [];

    /** @param iterable<array<string, mixed>|null> $figures */
    public static function prefetch(iterable $figures): void
    {
        $missing = [];
        foreach ($figures as $figure) {
            // Pictures are files of ours already; nothing to render.
            if (! is_array($figure) || ($figure['kind'] ?? null) === 'image') {
                continue;
            }
            $key = self::key($figure);
            if (! isset($missing[$key]) && ! array_key_exists($key, self::$memory) && ! self::loadFromDisk($key)) {
                $missing[$key] = $figure;
            }
        }

        for ($round = 0; self::enabled() && $round < 2 && $missing !== []; $round++) {
            $missing = self::fetchBatch($missing);
        }

        foreach (array_keys($missing) as $key) {
            self::$memory[$key] = false;
        }
    }

    /** The figure as export HTML: a centred image, or '' when it could not be drawn. */
    public static function html(?array $figure, int $maxWidth = self::DISPLAY_WIDTH): string
    {
        if (($figure['kind'] ?? null) === 'image') {
            return self::picture($figure, $maxWidth);
        }
        $image = $figure ? self::get($figure) : null;
        if ($image === null) {
            return '';
        }
        [$png, $w, $h] = $image;
        $width = min($maxWidth, $w);
        $height = (int) round($h * $width / max(1, $w));
        $alt = htmlspecialchars((string) ($figure['alt'] ?? ''), ENT_QUOTES, 'UTF-8');

        return '<img class="figure" width="'.$width.'" height="'.$height.'" style="width:'.$width.'px;height:'.$height.'px"'
            .' alt="'.$alt.'" src="data:image/png;base64,'.base64_encode($png).'" />';
    }

    /** @return array{0: string, 1: int, 2: int}|null PNG bytes and display size */
    public static function get(array $figure): ?array
    {
        $key = self::key($figure);
        if (! array_key_exists($key, self::$memory) && ! self::loadFromDisk($key)) {
            self::prefetch([$figure]);
        }

        return self::$memory[$key] ?: null;
    }

    /**
     * A stored picture, embedded, with the credit its license asks for in
     * small print beneath it.
     */
    private static function picture(array $figure, int $maxWidth = self::DISPLAY_WIDTH): string
    {
        $bytes = FigurePictures::bytes((string) ($figure['file'] ?? ''));
        if ($bytes === null) {
            return '';
        }
        $w = (int) ($figure['width'] ?? 0) ?: 800;
        $h = (int) ($figure['height'] ?? 0) ?: 600;
        // As wide as a graph, never taller than about 9 cm.
        $width = min($maxWidth, $w, (int) round(($maxWidth * 0.85) * $w / max(1, $h)));
        $height = (int) round($h * $width / max(1, $w));
        $mime = str_ends_with($figure['file'], '.png') ? 'image/png' : 'image/jpeg';
        $alt = htmlspecialchars((string) ($figure['alt'] ?? ''), ENT_QUOTES, 'UTF-8');

        $html = '<img class="figure" width="'.$width.'" height="'.$height.'" style="width:'.$width.'px;height:'.$height.'px"'
            .' alt="'.$alt.'" src="data:'.$mime.';base64,'.base64_encode($bytes).'" />';

        $credit = array_filter([$figure['credit']['author'] ?? null, $figure['credit']['license'] ?? null]);
        if ($credit !== []) {
            $html .= '<br /><span style="font-size:7pt;color:#888">'.htmlspecialchars(implode(' · ', $credit), ENT_QUOTES, 'UTF-8').'</span>';
        }

        return $html;
    }

    /**
     * Why the renderer refuses this figure, or null when it draws it — or
     * when the renderer can't be reached, since a figure is only dropped on
     * the renderer's own word.
     */
    public static function invalid(array $figure): ?string
    {
        $why = null;
        self::validated($figure, $why);

        return $why;
    }

    /**
     * The figure as it should be saved: as it is when the renderer draws all
     * of it; nudged, when the renderer could only build a construction by
     * moving its points out of a special position; null when it cannot be
     * drawn ($why says why). Unchanged when the renderer can't be reached.
     *
     * @return array<string, mixed>|null
     */
    public static function validated(array $figure, ?string &$why = null): ?array
    {
        if (! self::enabled() || ($figure['kind'] ?? null) === 'image') {
            return $figure;
        }
        try {
            $response = self::request()->post((string) config('services.figures.render_url'), ['figure' => $figure, 'strict' => true]);
        } catch (Throwable) {
            return $figure;
        }
        if ($response->status() === 422) {
            $why = (string) ($response->json('message') ?? 'invalid');

            return null;
        }
        if ($response->successful() && $response->header('X-Figure-Repaired') === '1') {
            $repaired = FigureSpec::clean($response->json('figure'));
            $why = $repaired === null ? 'repair rejected' : null;

            return $repaired;
        }
        if ($response->successful()) {
            self::store(self::key($figure), $response);
        }

        return $figure;
    }

    public static function flushMemory(): void
    {
        self::$memory = [];
    }

    private static function enabled(): bool
    {
        return filled(config('services.figures.render_url')) && filled(config('services.figures.secret'));
    }

    private static function request()
    {
        return Http::withHeaders(['X-Figure-Secret' => (string) config('services.figures.secret')])
            ->acceptJson()->connectTimeout(4)->timeout(15);
    }

    private static function key(array $figure): string
    {
        return sha1(self::VERSION.'|'.json_encode($figure));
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
     * @param  array<string, array<string, mixed>>  $figures  key => figure
     * @return array<string, array<string, mixed>> the ones that failed (422s are final, not retried)
     */
    private static function fetchBatch(array $figures): array
    {
        $failed = [];
        foreach (array_chunk($figures, self::CONCURRENCY, true) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn (string $key) => $pool->as($key)
                        ->withHeaders(['X-Figure-Secret' => (string) config('services.figures.secret')])
                        ->acceptJson()->connectTimeout(4)->timeout(15)
                        ->post((string) config('services.figures.render_url'), ['figure' => $chunk[$key]]),
                    array_keys($chunk),
                ));
            } catch (Throwable) {
                $failed += $chunk;

                continue;
            }

            foreach ($chunk as $key => $figure) {
                $response = $responses[$key] ?? null;
                if ($response instanceof Response && $response->status() === 422) {
                    self::$memory[$key] = false;

                    continue;
                }
                if (! ($response instanceof Response) || ! $response->successful() || ! self::store($key, $response)) {
                    $failed[$key] = $figure;
                }
            }
        }

        return $failed;
    }

    private static function store(string $key, Response $response): bool
    {
        $png = $response->body();
        $sized = self::size($png, (int) $response->header('X-Figure-Width'));
        if ($sized === null) {
            return false;
        }
        try {
            Storage::disk('local')->put(self::path($key), $png);
        } catch (Throwable) {
            // A full disk costs the cache, not the export.
        }
        self::$memory[$key] = $sized;

        return true;
    }

    /**
     * PNG bytes and their display size. The route renders at twice the
     * figure's own size; display is half the pixels.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    private static function size(string $png, int $width = 0): ?array
    {
        $info = @getimagesizefromstring($png);
        if (! $info || ($info[2] ?? null) !== IMAGETYPE_PNG) {
            return null;
        }
        $w = $width > 0 ? $width : intdiv($info[0], 2);
        $h = (int) round($info[1] * $w / max(1, $info[0]));

        return [$png, $w, $h];
    }
}
