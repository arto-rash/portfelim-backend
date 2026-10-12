<?php

namespace App\Services;

use ZipArchive;

/**
 * Parses an official e-derslik textbook EPUB into structured curriculum data:
 * metadata (subject + grade + authors…), the table of contents (topic list),
 * and the lesson text split into numbered chapters ("1.1", "1.2", …).
 *
 * EPUB = a zip of XHTML. content.opf holds Dublin-Core metadata; toc.xhtml is
 * the navigation (clean topic titles); OEBPS/units/unit-N/pageM.xhtml hold the
 * lessons, whose bodies begin with "N.N. TITLE" section markers.
 */
class EpubExtractor
{
    /**
     * @return array{
     *   title: string, subject: string, grade: ?int, authors: ?string,
     *   publisher: ?string, isbn: ?string, description: ?string,
     *   topics: array<int, string>,
     *   chapters: array<int, array{section: ?string, title: string, text: string}>
     * }
     */
    public function parse(string $epubPath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($epubPath) !== true) {
            throw new \RuntimeException("Could not open EPUB: {$epubPath}");
        }

        $opfName = $this->firstName($zip, ['OEBPS/content.opf', 'content.opf']) ?? $this->findNameByExt($zip, 'opf');
        $opf = $opfName !== null ? (string) $zip->getFromName($opfName) : '';
        $opfDir = $opfName !== null ? rtrim(dirname($opfName), '.') : '';
        $opfDir = $opfDir === '' ? '' : $opfDir.'/';

        $meta = $this->parseMetadata($opf);

        $tocName = $this->firstName($zip, [$opfDir.'toc.xhtml', 'OEBPS/toc.xhtml', 'toc.xhtml']) ?? $this->findNameBySuffix($zip, 'toc.xhtml');
        $entries = $this->parseToc($tocName !== null ? (string) $zip->getFromName($tocName) : '', $opfDir);

        $topics = array_values(array_unique(array_map(fn ($e) => $e['title'], $entries)));
        [$pages, $sections] = $this->parseStructure($zip, $opf, $opfDir, $entries);

        $zip->close();

        return $meta + ['topics' => $topics, 'pages' => $pages, 'sections' => $sections];
    }

    /**
     * Join page text into chapters over the section ranges. Scanned pages carry
     * no text until OCR fills it in (the ingest step), so this is called after
     * any OCR has run.
     *
     * @param  array<int, array{href: string, text: string, image: ?string}>  $pages
     * @param  array<int, array{section: ?string, title: string, start: int, end: int}>  $sections
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    public function assembleChapters(array $pages, array $sections): array
    {
        $chapters = [];
        foreach ($sections as $s) {
            $body = '';
            for ($k = $s['start']; $k < $s['end']; $k++) {
                $body .= ' '.($pages[$k]['text'] ?? '');
            }
            $body = trim((string) preg_replace('/\s+/u', ' ', $body));
            if (mb_strlen($body) < 60) {
                continue;
            }
            $chapters[] = [
                'section' => $s['section'],
                'title' => $s['title'],
                'text' => mb_substr($body, 0, 20000),
            ];
        }

        return $chapters;
    }

    /** Read specific zip entries (e.g. page scans) as raw binaries. @return array<string, string> */
    public function entryBinaries(string $epubPath, array $entries): array
    {
        $zip = new ZipArchive;
        if ($zip->open($epubPath) !== true) {
            return [];
        }
        $out = [];
        foreach (array_unique($entries) as $e) {
            $bin = $zip->getFromName($e);
            if ($bin !== false) {
                $out[$e] = $bin;
            }
        }
        $zip->close();

        return $out;
    }

    /**
     * @return array{title: string, subject: string, grade: ?int, authors: ?string, publisher: ?string, isbn: ?string, description: ?string}
     */
    private function parseMetadata(string $opf): array
    {
        $dc = fn (string $tag): ?string => ($v = $this->tagText($opf, 'dc:'.$tag)) !== '' ? $v : null;

        $title = (string) ($dc('title') ?? '');
        $description = $dc('description');

        // Grade: the standalone number in the title (Fizika - 11), else from the
        // description ("11-ci sinfi üçün").
        $grade = null;
        if (preg_match('/\b(1[01]|[1-9])\b/u', $title, $m)) {
            $grade = (int) $m[1];
        } elseif ($description && preg_match('/(\d{1,2})[\s-]*c[iı]\s*sin/ui', $description, $m)) {
            $grade = (int) $m[1];
        }

        // Subject: title minus the grade number, trailing parenthetical and dashes.
        $subject = preg_replace('/\s*\(.*?\)\s*/u', ' ', $title) ?? $title;
        $subject = preg_replace('/[\s-]*\b(1[01]|[1-9])\b.*$/u', '', $subject) ?? $subject;
        $subject = trim((string) preg_replace('/\s+/u', ' ', $subject));

        return [
            'title' => $title,
            'subject' => $subject,
            'grade' => $grade,
            'authors' => $dc('creator'),
            'publisher' => $dc('publisher'),
            'isbn' => $dc('identifier'),
            'description' => $description !== null ? trim(html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null,
        ];
    }

    /**
     * The navigation entries in order, each with its clean title and the page it
     * starts on. The href is the reliable topic boundary (body "N.N" markers are
     * unreliable — figure/equation numbers collide with them).
     *
     * @return array<int, array{title: string, href: ?string}>
     */
    private function parseToc(string $tocXhtml, string $opfDir): array
    {
        preg_match_all('#<a\b([^>]*)>(.*?)</a>#si', $tocXhtml, $m, PREG_SET_ORDER);
        $entries = [];
        foreach ($m as $a) {
            $title = trim(html_entity_decode((string) preg_replace('/<[^>]+>/', '', $a[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $title = trim((string) preg_replace('/\s+/u', ' ', $title));
            if (mb_strlen($title) < 3 || $title === 'Cild') {
                continue;
            }
            $href = preg_match('/href="([^"#]+)/i', $a[1], $hm) ? $this->resolveHref($opfDir, $hm[1]) : null;
            $entries[] = ['title' => $title, 'href' => $href];
        }

        return $entries;
    }

    /**
     * Build (1) the ordered lesson pages with their extracted text + scan image
     * entry, and (2) the section ranges (ToC boundaries) over those pages.
     * Numbering schemes vary by book ("1.1 Title", "1 Title", or no number), so
     * the section is optional; a topic spans to the next distinct start page.
     *
     * @param  array<int, array{title: string, href: ?string}>  $entries
     * @return array{0: array<int, array{href: string, text: string, image: ?string}>, 1: array<int, array{section: ?string, title: string, start: int, end: int}>}
     */
    private function parseStructure(ZipArchive $zip, string $opf, string $opfDir, array $entries): array
    {
        // Reading order of pages from the spine (idref -> manifest href).
        $manifest = [];
        if (preg_match_all('#<item\b[^>]*id="([^"]+)"[^>]*href="([^"]+)"#i', $opf, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $it) {
                $manifest[$it[1]] = $this->resolveHref($opfDir, $it[2]);
            }
        }
        $order = [];
        if (preg_match_all('#<itemref\b[^>]*idref="([^"]+)"#i', $opf, $sm)) {
            foreach ($sm[1] as $id) {
                if (isset($manifest[$id])) {
                    $order[] = $manifest[$id];
                }
            }
        }
        $pos = array_flip($order);

        // Per-page: HTML text; when empty, the full-page scan image (for OCR).
        $pages = [];
        foreach ($order as $href) {
            $raw = (string) $zip->getFromName($href);
            $text = $this->plainText($raw);
            $image = $text === '' ? $this->pageImage($raw, $href) : null;
            $pages[] = ['href' => $href, 'text' => $text, 'image' => $image];
        }

        // ToC boundaries → section start indexes into $pages.
        $points = [];
        foreach ($entries as $e) {
            $href = $e['href'];
            if ($href === null || ! isset($pos[$href]) || preg_match('#(cover|info|toc|title)\.x?html?$#i', $href)) {
                continue;
            }
            $idx = $pos[$href];
            if ($points !== [] && end($points)['start'] === $idx) {
                continue; // sub-heading on the same page as the previous topic
            }
            $section = null;
            $title = $e['title'];
            if (preg_match('/^(\d{1,2}(?:\.\d{1,2})?)\.?\s+(.+)$/u', $title, $tm)) {
                $section = $tm[1];
                $title = trim($tm[2]);
            }
            $points[] = ['start' => $idx, 'section' => $section, 'title' => $title];
        }

        $sections = [];
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            $sections[] = [
                'section' => $points[$i]['section'],
                'title' => $points[$i]['title'],
                'start' => $points[$i]['start'],
                'end' => $i + 1 < $n ? $points[$i + 1]['start'] : count($order),
            ];
        }

        return [$pages, $sections];
    }

    /** Resolve a scanned page's full-size image (<img src>) to its zip entry. */
    private function pageImage(string $html, string $pageHref): ?string
    {
        if (! preg_match('/<img[^>]*src="([^"]+)"/i', $html, $m)) {
            return null;
        }

        return $this->resolveRelative(dirname($pageHref), $m[1]);
    }

    private function resolveHref(string $opfDir, string $href): string
    {
        $href = ltrim($href, './');

        return str_starts_with($href, $opfDir) ? $href : $opfDir.$href;
    }

    /** Resolve a relative path (with ../) against a base directory into a zip entry. */
    private function resolveRelative(string $baseDir, string $rel): string
    {
        $parts = explode('/', $baseDir);
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
            } else {
                $parts[] = $seg;
            }
        }

        return implode('/', array_filter($parts, fn ($p) => $p !== ''));
    }

    private function plainText(string $html): string
    {
        return self::htmlText($html);
    }

    /** The visible text of an (X)HTML page body. */
    public static function htmlText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html);
        $body = preg_match('#<body[^>]*>(.*)</body>#is', $html, $m) ? $m[1] : $html;

        return trim(html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $body), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @param  array<int, string>  $candidates */
    private function firstName(ZipArchive $zip, array $candidates): ?string
    {
        foreach ($candidates as $name) {
            if ($name !== '' && $zip->locateName($name) !== false) {
                return $name;
            }
        }

        return null;
    }

    private function findNameByExt(ZipArchive $zip, string $ext): ?string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), '.'.$ext)) {
                return $name;
            }
        }

        return null;
    }

    private function findNameBySuffix(ZipArchive $zip, string $needle): ?string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), strtolower($needle))) {
                return $name;
            }
        }

        return null;
    }

    private function tagText(string $xml, string $tag): string
    {
        if (preg_match('#<'.preg_quote($tag, '#').'\b[^>]*>(.*?)</'.preg_quote($tag, '#').'>#si', $xml, $m)) {
            return trim(html_entity_decode((string) preg_replace('/<[^>]+>/', '', $m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return '';
    }
}
