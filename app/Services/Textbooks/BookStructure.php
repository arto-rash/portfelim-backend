<?php

namespace App\Services\Textbooks;

/**
 * Turns table-of-contents entries (title + the page index it starts on) into
 * the section ranges EpubExtractor::assembleChapters() joins page text over —
 * shared by the reader and PDF sources so every source stores chapters alike.
 */
class BookStructure
{
    /**
     * @param  array<int, array{title: string, start: int, section?: ?string}>  $entries  in book order
     * @return array<int, array{section: ?string, title: string, start: int, end: int}>
     */
    public static function sections(array $entries, int $pageCount): array
    {
        usort($entries, fn ($a, $b) => $a['start'] <=> $b['start']);

        $points = [];
        foreach ($entries as $e) {
            if ($e['start'] < 0 || $e['start'] >= $pageCount) {
                continue;
            }
            if ($points !== [] && end($points)['start'] === $e['start']) {
                continue; // sub-heading on the same page as the previous topic
            }
            $section = $e['section'] ?? null;
            $title = $e['title'];
            if (preg_match('/^(\d{1,2}(?:\.\d{1,2})?)\.?\s+(.+)$/u', $title, $tm)) {
                $section ??= $tm[1];
                $title = trim($tm[2]);
            }
            $points[] = ['start' => $e['start'], 'section' => $section, 'title' => $title];
        }

        $sections = [];
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            $sections[] = $points[$i] + ['end' => $i + 1 < $n ? $points[$i + 1]['start'] : $pageCount];
        }

        return array_map(fn ($s) => ['section' => $s['section'], 'title' => $s['title'], 'start' => $s['start'], 'end' => $s['end']], $sections);
    }
}
