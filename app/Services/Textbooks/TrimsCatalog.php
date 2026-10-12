<?php

namespace App\Services\Textbooks;

/**
 * trims.edu.az – the ministry's register of textbooks in use, with the newest
 * edition of each as a PDF. The listing (site/search.php, "İstifadədə olan
 * dərsliklər") gives id → title; each resource page (site/resource.php?id=N)
 * gives the PDF link (noduploads/book/<slug>-<ts>.pdf) and metadata.
 */
class TrimsCatalog
{
    public const LISTING_PATH = '/site/search.php?search=ok&category_id=c-1';

    /**
     * @return array<int, array{id: string, title: string}>
     */
    public static function parseListing(string $html): array
    {
        $out = [];
        foreach (array_slice(explode('<li', $html), 1) as $item) {
            if (! preg_match('/resource\.php\?id=(\d+)/', $item, $m)) {
                continue;
            }
            $title = preg_match('#<h1[^>]*>(.*?)</h1>#si', $item, $h) ? self::clean($h[1])
                : (preg_match('/<img[^>]*alt="([^"]+)"/i', $item, $a) ? self::clean($a[1]) : '');
            if ($title !== '' && ! isset($out[$m[1]])) {
                $out[$m[1]] = ['id' => $m[1], 'title' => $title];
            }
        }

        return array_values($out);
    }

    /**
     * @return array{title: ?string, pdf: ?string, language: ?string, subject: ?string, grade: ?string, authors: ?string, grif: ?string}
     */
    public static function parseResource(string $html, string $pageUrl): array
    {
        $field = function (string $label) use ($html): ?string {
            return preg_match('#<h2[^>]*>\s*'.preg_quote($label, '#').'\s*</h2>\s*<p[^>]*>(.*?)</p>#siu', $html, $m)
                ? (self::clean($m[1]) ?: null) : null;
        };

        $pdf = preg_match('/href="([^"]*noduploads\/[^"]+\.pdf)"/i', $html, $m) ? ReaderSource::resolveUrl($pageUrl, $m[1]) : null;
        // The page's own heading (the logo is an <h1 class="logo">).
        $title = preg_match('#<h1>(.*?)</h1>#si', $html, $t) ? self::clean($t[1]) : null;

        return [
            'title' => $title,
            'pdf' => $pdf,
            'language' => $field('Tədris dili') ?? $field('Resursun dili'),
            'subject' => $field('Fənn'),
            'grade' => $field('Təhsil dövrü'),
            'authors' => $field('Müəlliflər'),
            'grif' => $field('Qrif nömrəsi'),
        ];
    }

    private static function clean(string $html): string
    {
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }
}
