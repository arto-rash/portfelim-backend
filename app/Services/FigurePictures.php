<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pictures under questions: uploaded by the teacher, or found among
 * openly-licensed images (Openverse, which includes Wikimedia Commons) and
 * picked by the model.
 *
 * Every picture is our own copy — downloaded, checked to be an image,
 * resized to at most MAX_SIDE and stored once by content hash — never a
 * link to someone else's server: the quiz must not break when they move a
 * file, and students' browsers should not call third parties. Found
 * pictures keep their credit (author, license, link) for the caption the
 * licenses require.
 */
final class FigurePictures
{
    public const DIR = 'figures';

    private const MAX_SIDE = 1600;

    private const MAX_BYTES = 8 * 1024 * 1024;

    /** Licenses that allow reuse in a test a teacher hands out: no "non-commercial", no "no derivatives". */
    private const LICENSES = ['cc0', 'pdm', 'by', 'by-sa'];

    private const SEARCH_URL = 'https://api.openverse.org/v1/images/';

    /**
     * Store an image's bytes as a figure picture.
     *
     * @return array{file: string, width: int, height: int}|null null when the bytes are not an image we can read
     */
    public static function store(string $bytes): ?array
    {
        if (strlen($bytes) === 0 || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return null;
        }

        [$w, $h] = [imagesx($src), imagesy($src)];
        $k = min(1, self::MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));

        // On white: transparent diagrams print as they look on screen.
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        // Line drawings stay PNG (sharp edges); photos become JPEG (small).
        $png = $info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF;
        ob_start();
        $png ? imagepng($out, null, 9) : imagejpeg($out, null, 86);
        $encoded = (string) ob_get_clean();

        $file = sha1($encoded).($png ? '.png' : '.jpg');
        Storage::disk('local')->put(self::DIR.'/'.substr($file, 0, 2).'/'.$file, $encoded);

        return ['file' => $file, 'width' => $nw, 'height' => $nh];
    }

    /** The stored bytes of a picture, or null. Only names this class made are accepted. */
    public static function bytes(string $file): ?string
    {
        if (! self::validName($file)) {
            return null;
        }
        $path = self::DIR.'/'.substr($file, 0, 2).'/'.$file;

        return Storage::disk('local')->exists($path) ? (string) Storage::disk('local')->get($path) : null;
    }

    public static function validName(string $file): bool
    {
        return preg_match('/^[a-f0-9]{40}\.(jpg|png)$/', $file) === 1;
    }

    /**
     * Openly-licensed pictures for a query, best first.
     *
     * @return list<array{id: string, title: string, thumbnail: string, credit: array{author: string, license: string, source_url: string}}>
     */
    public static function search(string $query, int $limit = 12): array
    {
        $query = trim(mb_substr($query, 0, 120));
        if ($query === '') {
            return [];
        }
        try {
            $search = fn (bool $signed) => Http::acceptJson()->connectTimeout(4)->timeout(10)
                ->withHeaders(self::headers(self::SEARCH_URL, $signed))
                ->get(self::SEARCH_URL, [
                    'q' => $query,
                    'license' => implode(',', self::LICENSES),
                    'page_size' => min(20, $limit),
                    'mature' => 'false',
                ]);
            $response = $search(true);
            // A token Openverse no longer takes: forgotten, and the search asked again without it.
            if ($response->status() === 401) {
                Cache::forget(self::TOKEN_CACHE);
                $response = $search(false);
            }
        } catch (Throwable $e) {
            Log::warning('pictures: search failed', ['error' => $e->getMessage()]);

            return [];
        }
        if (! $response->successful()) {
            return [];
        }

        $results = [];
        foreach ((array) $response->json('results') as $r) {
            if (! in_array($r['license'] ?? '', self::LICENSES, true) || empty($r['id']) || empty($r['url'])) {
                continue;
            }
            $results[] = [
                'id' => (string) $r['id'],
                'title' => mb_substr((string) ($r['title'] ?? ''), 0, 120),
                'thumbnail' => (string) ($r['thumbnail'] ?? ''),
                'url' => (string) $r['url'],
                'credit' => self::credit($r),
            ];
        }

        return array_slice($results, 0, $limit);
    }

    /**
     * Download one search result and store it. Only results of our own
     * search are fetched — never an arbitrary URL from a client.
     *
     * @param  array{url: string, thumbnail?: string, credit: array<string, string>}  $result
     * @return array{file: string, width: int, height: int, credit: array<string, string>}|null
     */
    public static function import(array $result): ?array
    {
        foreach (self::rasterSources($result) as $url) {
            try {
                $response = Http::connectTimeout(4)->timeout(15)
                    ->withHeaders(self::headers($url))
                    ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https']]])
                    ->get($url);
            } catch (Throwable) {
                continue;
            }
            if (! $response->successful() || ! str_starts_with((string) $response->header('Content-Type'), 'image/')) {
                continue;
            }
            $stored = self::store($response->body());
            if ($stored !== null) {
                return $stored + ['credit' => $result['credit']];
            }
        }

        return null;
    }

    /**
     * Find a picture for a generated question: search, let the model pick
     * the one that clearly shows the subject (or none), import it.
     *
     * @return array<string, mixed>|null the figure, or null when nothing suitable was found
     */
    public static function find(string $query, string $alt, OpenRouterService $ai, string $answer = ''): ?array
    {
        // The model's phrase first; then plainer ones, which open collections
        // answer far more often ("cross-section of a vein with valves diagram"
        // -> "vein valves" -> "vein").
        foreach (self::queries($query) as $q) {
            $candidates = array_slice(self::search($q, 8), 0, 6);
            if ($candidates === []) {
                continue;
            }
            $choice = $ai->pickPicture($query, array_map(self::preview(...), $candidates), $answer);
            if ($choice === null || ! isset($candidates[$choice])) {
                continue;
            }
            $stored = self::import($candidates[$choice]);
            if ($stored !== null) {
                return ['v' => 1, 'kind' => 'image'] + $stored + ['query' => $query, 'alt' => $alt];
            }
        }

        return null;
    }

    /** @return list<string> the phrase, then plainer versions of it */
    public static function queries(string $query): array
    {
        $words = preg_split('/\s+/', strtolower(trim($query))) ?: [];
        $noise = ['a', 'an', 'the', 'of', 'with', 'and', 'in', 'on', 'showing', 'shows', 'labeled', 'labelled', 'unlabeled', 'diagram', 'cross-section', 'section', 'picture', 'photo', 'image', 'illustration'];
        $core = array_values(array_filter($words, fn ($w) => ! in_array($w, $noise, true)));

        return array_values(array_unique(array_filter([
            trim($query),
            implode(' ', array_slice($core, 0, 3)),
            implode(' ', array_slice($core, 0, 1)),
        ], fn ($q) => $q !== '')));
    }

    /**
     * A small raster the model (and the editor) can look at: Openverse's
     * thumbnail fails for SVG diagrams, so those use Wikimedia's own render.
     */
    public static function preview(array $result): string
    {
        if (preg_match('#^https://upload\.wikimedia\.org/wikipedia/commons/(\w/\w\w)/([^/]+\.svg)$#i', (string) ($result['url'] ?? ''), $m)) {
            return "https://upload.wikimedia.org/wikipedia/commons/thumb/{$m[1]}/{$m[2]}/500px-{$m[2]}.png";
        }

        return (string) ($result['thumbnail'] ?? '');
    }

    /** Where to get pixels for a result: the original if raster, Wikimedia's PNG render of an SVG, else Openverse's thumbnail. */
    private static function rasterSources(array $result): array
    {
        $url = (string) ($result['url'] ?? '');
        $sources = [];
        if (preg_match('#^https://upload\.wikimedia\.org/wikipedia/commons/(\w/\w\w)/([^/]+\.svg)$#i', $url, $m)) {
            $sources[] = "https://upload.wikimedia.org/wikipedia/commons/thumb/{$m[1]}/{$m[2]}/960px-{$m[2]}.png";
        } elseif (preg_match('#^https://[^/]+/.+\.(jpe?g|png|webp|gif)(\?.*)?$#i', $url)) {
            $sources[] = $url;
        }
        if (! empty($result['thumbnail']) && str_starts_with($result['thumbnail'], 'https://api.openverse.org/')) {
            $sources[] = $result['thumbnail'];
        }

        return $sources;
    }

    /** @return array{author: string, license: string, source_url: string} */
    private static function credit(array $r): array
    {
        $license = strtoupper((string) ($r['license'] ?? ''));
        $license = match ($license) {
            'CC0' => 'CC0',
            'PDM' => 'Public domain',
            default => 'CC '.$license.(! empty($r['license_version']) ? ' '.$r['license_version'] : ''),
        };

        return [
            'author' => mb_substr(trim((string) ($r['creator'] ?? '')), 0, 80),
            'license' => $license,
            'source_url' => (string) ($r['foreign_landing_url'] ?? ''),
        ];
    }

    /** Wikimedia asks every client to say who it is and how to reach them. */
    private const TOKEN_URL = 'https://api.openverse.org/v1/auth_tokens/token/';

    private const TOKEN_CACHE = 'openverse:token';

    /**
     * Headers for a request: who we are, and — to Openverse's own API, when
     * we have a registered key — its bearer token, which lifts the anonymous
     * rate limit.
     *
     * @return array<string, string>
     */
    private static function headers(string $url, bool $signed = true): array
    {
        $headers = ['User-Agent' => self::userAgent()];
        if ($signed && str_starts_with($url, 'https://api.openverse.org/') && ($token = self::token()) !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $headers;
    }

    /**
     * Openverse's access token for our registered key (client credentials),
     * kept until shortly before it expires. Null without a key, or while
     * Openverse refuses it (an unverified key): searches then go anonymous,
     * and the refusal is remembered for a few minutes, not asked every time.
     */
    public static function token(): ?string
    {
        $id = (string) config('services.openverse.client_id');
        $secret = (string) config('services.openverse.client_secret');
        if ($id === '' || $secret === '') {
            return null;
        }
        $cached = Cache::get(self::TOKEN_CACHE);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(4)->timeout(10)
                ->withHeaders(['User-Agent' => self::userAgent()])
                ->post(self::TOKEN_URL, ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret]);
        } catch (Throwable) {
            return null;
        }
        $token = $response->successful() ? $response->json('access_token') : null;
        if (! is_string($token) || $token === '') {
            Log::warning('pictures: Openverse refused our key', ['status' => $response->status()]);
            Cache::put(self::TOKEN_CACHE, '', now()->addMinutes(5));

            return null;
        }
        Cache::put(self::TOKEN_CACHE, $token, now()->addSeconds(max(60, (int) $response->json('expires_in', 3600) - 120)));

        return $token;
    }

    private static function userAgent(): string
    {
        return 'JabishBot/1.0 (https://jabish.az; artoghrul@jabish.az)';
    }
}
