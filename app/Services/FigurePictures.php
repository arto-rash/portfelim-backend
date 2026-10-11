<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pictures under questions: uploaded by the teacher, or found on the web
 * (Google Images through serper.dev; without its key, the openly licensed
 * images of Openverse, which includes Wikimedia Commons) and picked by the
 * teacher or the model.
 *
 * Every picture is our own copy — downloaded, checked to be an image,
 * resized to at most MAX_SIDE and stored once by content hash — never a
 * link to someone else's server: the quiz must not break when they move a
 * file, and students' browsers should not call third parties. Found
 * pictures keep a small credit under them: the site they came from (web
 * search), or author and license (Openverse).
 */
final class FigurePictures
{
    public const DIR = 'figures';

    private const MAX_SIDE = 1600;

    private const MAX_BYTES = 8 * 1024 * 1024;

    /** Licenses that allow reuse in a test a teacher hands out: no "non-commercial", no "no derivatives". */
    private const LICENSES = ['cc0', 'pdm', 'by', 'by-sa'];

    private const SEARCH_URL = 'https://api.openverse.org/v1/images/';

    private const SERPER_URL = 'https://google.serper.dev/images';

    /** Image hosts often refuse anything that does not look like a browser. */
    private const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';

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
     * Pictures for a query, best first: Google Images when the Serper key is
     * set, else Openverse's openly licensed ones.
     *
     * @return list<array{id: string, title: string, thumbnail: string, url: string, web?: bool, credit: array<string, string>}>
     */
    public static function search(string $query, int $limit = 12, ?string $language = null): array
    {
        $query = trim(mb_substr($query, 0, 120));
        if ($query === '') {
            return [];
        }
        if ((string) config('services.serper.key') !== '') {
            return self::searchWeb($query, $limit, $language);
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
     * Google's market for a test language: Azerbaijani searches as Azerbaijan,
     * Russian in Russian, English (and anything unknown) worldwide.
     */
    private const MARKETS = [
        'azerbaijani' => ['gl' => 'az', 'hl' => 'az'], 'az' => ['gl' => 'az', 'hl' => 'az'],
        'russian' => ['hl' => 'ru'], 'ru' => ['hl' => 'ru'],
        'turkish' => ['hl' => 'tr'], 'german' => ['hl' => 'de'], 'french' => ['hl' => 'fr'], 'spanish' => ['hl' => 'es'], 'arabic' => ['hl' => 'ar'],
    ];

    /**
     * Google Images through serper.dev. The test's language chooses the
     * market (MARKETS); without one, the query's own letters do: Azerbaijani
     * letters search as Azerbaijan, Cyrillic as Russian, anything else
     * (English, "C++ class") worldwide — Google matches the query's language
     * by itself, so nothing narrower is asked.
     *
     * @return list<array{id: string, title: string, thumbnail: string, url: string, web: bool, credit: array<string, string>}>
     */
    private static function searchWeb(string $query, int $limit, ?string $language = null): array
    {
        $body = ['q' => $query, 'num' => 20];
        $language = strtolower(trim((string) $language));
        if ($language !== '' && $language !== 'auto') {
            $body += self::MARKETS[$language] ?? [];
        } elseif (preg_match('/[əğış]/iu', $query)) {
            $body += ['gl' => 'az', 'hl' => 'az'];
        } elseif (preg_match('/\p{Cyrillic}/u', $query)) {
            $body += ['hl' => 'ru'];
        }
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(4)->timeout(10)
                ->withHeaders(['X-API-KEY' => (string) config('services.serper.key')])
                ->post(self::SERPER_URL, $body);
        } catch (Throwable $e) {
            Log::warning('pictures: web search failed', ['error' => $e->getMessage()]);

            return [];
        }
        if (! $response->successful()) {
            Log::warning('pictures: web search refused', ['status' => $response->status()]);

            return [];
        }

        $results = [];
        foreach ((array) $response->json('images') as $r) {
            $url = (string) ($r['imageUrl'] ?? '');
            $thumb = (string) ($r['thumbnailUrl'] ?? '');
            if (! self::webUrl($url) || ! str_starts_with($thumb, 'https://')) {
                continue;
            }
            $link = (string) ($r['link'] ?? '');
            $domain = preg_replace('/^www\./', '', strtolower((string) (parse_url($link, PHP_URL_HOST) ?: ($r['domain'] ?? ''))));
            $results[] = [
                'id' => 'g'.substr(sha1($url), 0, 24),
                'title' => mb_substr((string) ($r['title'] ?? ''), 0, 120),
                'thumbnail' => $thumb,
                'url' => $url,
                'web' => true,
                'credit' => array_filter([
                    'author' => mb_substr($domain, 0, 80),
                    'source_url' => self::webUrl($link) ? $link : '',
                ]),
            ];
        }

        return array_slice($results, 0, $limit);
    }

    /**
     * Download one search result and store it. Only results of our own
     * search are fetched — never an arbitrary URL from a client — and never
     * from a private address, nor more than MAX_BYTES.
     *
     * @param  array{url: string, thumbnail?: string, web?: bool, credit: array<string, string>}  $result
     * @return array{file: string, width: int, height: int, credit: array<string, string>}|null
     */
    public static function import(array $result): ?array
    {
        $web = ($result['web'] ?? false) === true;
        foreach (self::rasterSources($result) as $url) {
            if (! self::publicUrl($url)) {
                continue;
            }
            $headers = self::headers($url);
            if ($web && ! str_contains($url, 'wikimedia.org/')) {
                // As a browser that came from the page: hotlink guards let that through.
                $headers = ['User-Agent' => self::BROWSER_UA, 'Accept' => 'image/avif,image/webp,image/png,image/*;q=0.8,*/*;q=0.5']
                    + (! empty($result['credit']['source_url']) ? ['Referer' => $result['credit']['source_url']] : []);
            }
            try {
                $response = Http::connectTimeout(4)->timeout(15)
                    ->withHeaders($headers)
                    ->withOptions([
                        'allow_redirects' => [
                            'max' => 3,
                            'protocols' => $web ? ['http', 'https'] : ['https'],
                            'on_redirect' => function ($request, $response, $uri) {
                                if (! self::publicUrl((string) $uri)) {
                                    throw new \RuntimeException('redirect to a private address');
                                }
                            },
                        ],
                        'on_headers' => function ($response) {
                            if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                                throw new \RuntimeException('picture too large');
                            }
                        },
                        'curl' => [CURLOPT_MAXFILESIZE => self::MAX_BYTES],
                    ])
                    ->get($url);
            } catch (Throwable) {
                continue;
            }
            // Web servers label pictures loosely: store() itself checks the bytes are an image.
            if (! $response->successful() || str_starts_with((string) $response->header('Content-Type'), 'text/')) {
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
     * The model writes the query in the test's language, then " | " and the
     * same in English ("строение сердца человека | human heart diagram"):
     * the test's language is searched in its own market first, so labels
     * come in that language, and the English words worldwide only when that
     * finds nothing.
     *
     * @return array<string, mixed>|null the figure, or null when nothing suitable was found
     */
    public static function find(string $query, string $alt, OpenRouterService $ai, string $answer = '', ?string $language = null): ?array
    {
        [$query, $english] = self::split($query);
        if ($query === '') {
            return null;
        }

        // The model's phrase first; then plainer ones, which open collections
        // answer far more often ("cross-section of a vein with valves diagram"
        // -> "vein valves" -> "vein").
        $attempts = array_map(fn ($q) => [$q, $language], self::queries($query));
        if ($english !== '' && mb_strtolower($english) !== mb_strtolower($query)) {
            foreach (array_slice(self::queries($english), 0, 2) as $q) {
                $attempts[] = [$q, 'English'];
            }
        }

        foreach ($attempts as [$q, $market]) {
            $candidates = array_slice(self::search($q, 8, $market), 0, 6);
            if ($candidates === []) {
                continue;
            }
            $choice = $ai->pickPicture($query, array_map(self::preview(...), $candidates), $answer, $language);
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

    /**
     * The query in the test's language and its English twin, from "… | …".
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $query): array
    {
        $parts = array_map('trim', explode('|', $query, 2));

        return [$parts[0], $parts[1] ?? ''];
    }

    /** @return list<string> the phrase, then plainer versions of it */
    public static function queries(string $query): array
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim($query))) ?: [];
        $noise = [
            'a', 'an', 'the', 'of', 'with', 'and', 'in', 'on', 'showing', 'shows', 'labeled', 'labelled', 'unlabeled', 'diagram', 'cross-section', 'section', 'picture', 'photo', 'image', 'illustration',
            'и', 'в', 'на', 'с', 'со', 'из', 'схема', 'схемы', 'диаграмма', 'рисунок', 'фото', 'изображение', 'картинка', 'разрез', 'строение', 'подписями',
            'və', 'ilə', 'sxem', 'sxemi', 'diaqram', 'diaqramı', 'şəkil', 'şəkli', 'foto', 'təsvir', 'kəsik', 'kəsiyi', 'quruluşu',
        ];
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

    /**
     * Where to get pixels for a result: the original if raster, Wikimedia's
     * PNG render of an SVG; then the search's own thumbnail (Google's for a
     * web result, Openverse's otherwise) when the original won't come.
     */
    private static function rasterSources(array $result): array
    {
        $url = (string) ($result['url'] ?? '');
        $web = ($result['web'] ?? false) === true;
        $sources = [];
        if (preg_match('#^https://upload\.wikimedia\.org/wikipedia/commons/(\w/\w\w)/([^/]+\.svg)$#i', $url, $m)) {
            $sources[] = "https://upload.wikimedia.org/wikipedia/commons/thumb/{$m[1]}/{$m[2]}/960px-{$m[2]}.png";
        } elseif ($web ? self::webUrl($url) : preg_match('#^https://[^/]+/.+\.(jpe?g|png|webp|gif)(\?.*)?$#i', $url)) {
            $sources[] = $url;
        }
        $thumb = (string) ($result['thumbnail'] ?? '');
        if ($web ? str_starts_with($thumb, 'https://') : str_starts_with($thumb, 'https://api.openverse.org/')) {
            $sources[] = $thumb;
        }

        return $sources;
    }

    /** An http(s) address with a host, nothing else (no file:, no data:). */
    private static function webUrl(string $url): bool
    {
        return strlen($url) <= 2000 && preg_match('#^https?://[^\s/?\#@]+([/?\#][^\s]*)?$#i', $url) === 1;
    }

    /**
     * Safe to fetch from the server: http(s), and its host is only public
     * addresses — never this machine, the private network or cloud metadata.
     */
    public static function publicUrl(string $url): bool
    {
        if (! self::webUrl($url)) {
            return false;
        }
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        if ($host === '') {
            return false;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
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
