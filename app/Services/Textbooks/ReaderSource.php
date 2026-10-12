<?php

namespace App\Services\Textbooks;

use App\Services\EpubExtractor;

/**
 * e-derslik's online reader (player/index3.php?book_id=N) for the books that
 * have no EPUB download. The reader page carries the topic list ("Mövzular":
 * unit headings + topic links to their first page) and the page order; every
 * page is a plain XHTML file (books/N/units/unit-K/pageM.xhtml) with real text.
 */
class ReaderSource
{
    /**
     * @return array{pages: array<int, string>, units: array<int, array{title: string, entries: array<int, array{title: string, href: string}>}>}
     */
    public static function parseReader(string $html, string $id): array
    {
        $pathRe = 'books/'.preg_quote($id, '~').'/units/[^"#\s]+?\.xhtml';

        // Topic boxes: <div class="box"><h6>BÖLMƏ 1. …</h6><ul><li><a href="#books/…">1. Title</a>…
        $units = [];
        if (preg_match_all('#<h6[^>]*>(.*?)</h6>(.*?)(?=<h6|<div class="inner-item"|$)#si', $html, $boxes, PREG_SET_ORDER)) {
            foreach ($boxes as $b) {
                preg_match_all('~<a\s[^>]*href="#('.$pathRe.')"[^>]*>(.*?)</a>~si', $b[2], $links, PREG_SET_ORDER);
                $entries = [];
                foreach ($links as $l) {
                    $title = self::clean($l[2]);
                    if ($title !== '') {
                        $entries[] = ['title' => $title, 'href' => $l[1]];
                    }
                }
                if ($entries !== []) {
                    $units[] = ['title' => self::clean($b[1]), 'entries' => $entries];
                }
            }
        }

        // Page order: the page picker (<option value="books/…">), else every page link.
        preg_match_all('~<option[^>]*value="('.$pathRe.')"~i', $html, $om);
        $pages = $om[1] ?? [];
        if ($pages === []) {
            preg_match_all('~href="#('.$pathRe.')"~i', $html, $am);
            $pages = $am[1] ?? [];
        }

        return ['pages' => array_values(array_unique($pages)), 'units' => $units];
    }

    /**
     * Fetch and parse one reader book.
     *
     * @param  callable(string, int=): ?string  $get
     * @return ?array{title: string, topics: array<int, string>, pages: array, sections: array}
     */
    public static function fetch(string $base, string $id, callable $get, int $delayMs = 200, ?callable $progress = null): ?array
    {
        $html = $get("{$base}/player/index3.php?book_id={$id}");
        if ($html === null) {
            return null;
        }
        $r = self::parseReader($html, $id);
        if ($r['pages'] === []) {
            return null;
        }

        $pages = [];
        foreach ($r['pages'] as $path) {
            $url = "{$base}/{$path}";
            $raw = (string) $get($url);
            $text = EpubExtractor::htmlText($raw);
            $pages[] = ['href' => $path, 'text' => $text, 'image' => $text === '' ? self::pageImage($raw, $url) : null];
            if ($progress) {
                $progress();
            }
            usleep($delayMs * 1000);
        }

        return self::assemble($r, $pages, preg_match('#<title>([^<]+)#i', $html, $tm) ? self::clean($tm[1]) : '');
    }

    /**
     * @param  array{pages: array<int, string>, units: array}  $r
     * @param  array<int, array{href: string, text: string, image: ?string}>  $pages
     */
    public static function assemble(array $r, array $pages, string $title): array
    {
        $pos = array_flip($r['pages']);
        $topics = [];
        $entries = [];
        foreach ($r['units'] as $u => $unit) {
            $topics[] = $unit['title'];
            // Topic numbers restart in every unit: "BÖLMƏ 2" + "3. Title" → section 2.3.
            $unitNo = preg_match('/(\d{1,2})/u', $unit['title'], $um) ? $um[1] : (string) ($u + 1);
            foreach ($unit['entries'] as $e) {
                $topics[] = $e['title'];
                if (! isset($pos[$e['href']])) {
                    continue;
                }
                $section = preg_match('/^(\d{1,2})\.?\s+\S/u', $e['title'], $nm) ? $unitNo.'.'.$nm[1] : null;
                $entries[] = ['title' => $e['title'], 'start' => $pos[$e['href']], 'section' => $section];
            }
        }

        return [
            'title' => $title,
            'topics' => array_values(array_unique($topics)),
            'pages' => $pages,
            'sections' => BookStructure::sections($entries, count($pages)),
        ];
    }

    /** A text-less page's scan: its first <img>, as an absolute URL. */
    public static function pageImage(string $html, string $pageUrl): ?string
    {
        if (! preg_match('/<img[^>]*src="([^"]+)"/i', $html, $m)) {
            return null;
        }

        return self::resolveUrl($pageUrl, $m[1]);
    }

    public static function resolveUrl(string $baseUrl, string $rel): string
    {
        if (preg_match('#^https?://#i', $rel)) {
            return $rel;
        }
        $p = parse_url($baseUrl);
        $root = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '');
        if (str_starts_with($rel, '/')) {
            return $root.$rel;
        }
        $parts = explode('/', trim(dirname($p['path'] ?? '/'), '/'));
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.' && $seg !== '') {
                $parts[] = $seg;
            }
        }

        return $root.'/'.implode('/', array_filter($parts, fn ($s) => $s !== ''));
    }

    private static function clean(string $html): string
    {
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }
}
