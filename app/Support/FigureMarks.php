<?php

namespace App\Support;

/**
 * The marks a question points at on its figure – "1 rəqəmi ilə qeyd
 * olunmuş ərazi", "A hərfi ilə göstərilən nöqtə", "отмеченный цифрой 2",
 * "the city marked B", "M nöqtəsi" – and whether the figure has them: a
 * map's numbered region or marker, a construction's or shape's point, a
 * graph's or chart's label. A question that names a mark its figure does
 * not show leaves the student looking for nothing (GenerateExamJob repairs
 * the figure once, else drops the question).
 */
class FigureMarks
{
    /** A number, or a list of them: "1", "1 və 2", "1, 2 и 3". */
    private const NUMS = '\d{1,2}(?:\s*(?:,|və ya|və|ya|или|и|and|or)\s*\d{1,2})*';

    /** A capital letter alone, or a list of them: "A", "A və B". */
    private const LETTERS = '[A-Z](?:\s*(?:,|və ya|və|ya|или|и|and|or)\s*[A-Z])*';

    /** Kinds whose points carry names: a letter called a point ("M nöqtəsi") must be one of them. */
    private const NAMED_POINTS = ['map', 'construction', 'shape'];

    /**
     * The labels the prompt points at that the figure does not show; [] when
     * it shows them all, or when the figure cannot be read (a photo).
     *
     * @param  array<string, mixed>|null  $figure
     * @param  array<int, array<string, mixed>|null>  $optionFigures
     * @return list<string>
     */
    public static function missing(string $prompt, ?array $figure, array $optionFigures = []): array
    {
        $figures = array_values(array_filter([$figure, ...$optionFigures], fn ($f) => is_array($f) && $f !== []));
        $kinds = array_map(fn ($f) => (string) ($f['kind'] ?? ''), $figures);
        // A photo's labels cannot be read; a picture still being looked for is judged once found.
        if (array_intersect($kinds, ['image', 'image_query']) !== []) {
            return [];
        }
        $points = array_intersect($kinds, self::NAMED_POINTS) !== [];
        // Without a figure, only a prompt that plainly talks about one (a map, "şəkildə") is held to its marks.
        if ($figures === [] && preg_match('/xəritə|şəkil|карт|рисун|map|figure|diagram/iu', $prompt) !== 1) {
            return [];
        }
        $wanted = self::referenced($prompt, $points);
        if ($wanted === []) {
            return [];
        }
        $have = [];
        $twice = [];
        foreach ($figures as $f) {
            $seen = [];
            foreach (self::labels($f) as $l) {
                $have[self::norm($l)] = true;
                // On a map a number is one place: "2" on four spots points at none of them.
                if (($f['kind'] ?? null) === 'map' && isset($seen[self::norm($l)])) {
                    $twice[self::norm($l)] = true;
                }
                $seen[self::norm($l)] = true;
            }
        }

        return array_values(array_filter($wanted, fn ($w) => ! isset($have[self::norm($w)]) || isset($twice[self::norm($w)])));
    }

    /**
     * Every number or letter the prompt points at as a mark on its figure.
     *
     * @return list<string>
     */
    public static function referenced(string $prompt, bool $namedPoints = true): array
    {
        // Maths is written $A$, \(A\): the letters are what count.
        $text = strip_tags(str_replace(['$', '\\(', '\\)', '\\text{', '\\mathrm{'], ' ', $prompt));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $list = '('.self::NUMS.'|'.self::LETTERS.')';
        $patterns = [
            // AZ: "1 rəqəmi ilə qeyd olunmuş", "A hərfi ilə göstərilən", "1 və 2 rəqəmləri ilə işarələnmiş", "3 ilə işarə edilmiş".
            '/(?<![\p{L}\d])'.$list.'\s+(?:(?:rəqəm|nömrə|hərf)(?:ləri|i|si|lə)?\s+(?:ilə\s+)?|ilə\s+)(?:\p{L}+\s+)?(?:işarə|qeyd|göstər|nömrələn|ayrıl)/u',
            // AZ: "2 rəqəmi altında", "4 nömrəli ərazi", "№ 3".
            '/(?<![\p{L}\d])'.$list.'\s+(?:rəqəm(?:i|ləri)|nömrə(?:si|ləri)|hərf(?:i|ləri))\s+altında/u',
            '/(?<![\p{L}\d])('.self::NUMS.')\s+nömrəli/u',
            '/№\s*('.self::NUMS.')/u',
            // RU: "отмеченный цифрой 1", "обозначенные буквами А и Б", "под номером 3".
            '/(?:(?:отмечен|обозначен|помечен|показан|выделен)\p{L}*\s+(?:на\s+\p{L}+\s+)?|под\s+)(?:цифр(?:ой|ами|ою)|номер(?:ом|ами)|букв(?:ой|ами|ою))\s+'.$list.'(?![\p{L}\d])/u',
            // EN: "marked 1", "labelled with the letter B", "numbered 2".
            '/\b(?:marked|labell?ed|numbered|indicated)\s+(?:on\s+the\s+\w+\s+)?(?:(?:with|by|as)\s+)?(?:the\s+)?(?:(?:numbers?|letters?|digits?)\s+)?'.$list.'(?![\p{L}\d])/u',
        ];
        if ($namedPoints) {
            // "M nöqtəsi" (not "elə M nöqtəsi" – one the student must find), "точка M", "point M".
            $patterns[] = '/(?<!elə )(?<![\p{L}\d\'])([A-Z][0-9\']*)\s+nöqtə(?:si|sində|sindən|sinə|sini|sinin|ləri)?(?![\p{L}])/u';
            $patterns[] = '/(?<![\p{L}])точк(?:а|е|и|ой|у)\s+([A-ZА-Я][0-9\']*)(?![\p{L}])/u';
            $patterns[] = '/\bpoints?\s+([A-Z][0-9\']*)(?![\p{L}\d(])/u';
        }
        $out = [];
        foreach ($patterns as $p) {
            if (preg_match_all($p, $text, $m)) {
                foreach ($m[1] as $hit) {
                    foreach (preg_split('/\s*(?:,|və ya|və|ya|или|и|and|or)\s*/u', trim($hit)) ?: [] as $one) {
                        if ($one !== '') {
                            $out[$one] = true;
                        }
                    }
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * Every label the figure shows: a map's numbers and markers, the names of
     * a construction's points, a shape's corners, a graph's or chart's names.
     *
     * @param  array<string, mixed>  $f
     * @return list<string>
     */
    public static function labels(array $f): array
    {
        $out = [];
        $add = function ($v) use (&$out) {
            if (is_string($v) || is_int($v) || is_float($v)) {
                $s = trim((string) $v);
                if ($s !== '') {
                    $out[] = $s;
                    // "A_1", "M (2; 3)", "1 – Kür": the name before the rest counts too.
                    if (preg_match('/^([\p{L}\d\']+)[\s_(–-]/u', $s, $m)) {
                        $out[] = $m[1];
                    }
                }
            }
        };
        switch ($f['kind'] ?? null) {
            case 'map':
                foreach ($f['numbered'] ?? [] as $u) {
                    $add($u['n'] ?? null);
                }
                foreach ($f['markers'] ?? [] as $m) {
                    $add($m['label'] ?? null);
                }
                break;
            case 'construction':
                foreach ($f['objects'] ?? [] as $o) {
                    if (! empty($o['style']['hidden'])) {
                        continue;
                    }
                    // A point is named by its id unless its label says otherwise (lib/figures/construction defaultLabel).
                    if (array_key_exists('label', $o)) {
                        $add($o['label']);
                    } elseif (preg_match('/^[A-Z][0-9\']*$/', (string) ($o['id'] ?? ''))) {
                        $add($o['id']);
                    }
                }
                break;
            case 'shape':
                $vertices = $f['vertices'] ?? null;
                if (! $vertices) {
                    $count = ['circle' => 1, 'triangle' => 3, 'right_triangle' => 3, 'polygon' => (int) ($f['dims']['n'] ?? 6)][$f['shape'] ?? ''] ?? 4;
                    $vertices = ($f['shape'] ?? '') === 'circle' ? ['O'] : array_slice(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'K', 'L', 'M', 'N'], 0, $count);
                }
                array_map($add, [...$vertices, ...($f['sides'] ?? []), ...($f['angles'] ?? [])]);
                break;
            case 'graph':
                foreach (['points', 'functions', 'segments', 'lines'] as $k) {
                    foreach ($f[$k] ?? [] as $x) {
                        $add($x['label'] ?? null);
                    }
                }
                break;
            case 'chart':
                array_map($add, $f['categories'] ?? []);
                foreach ($f['series'] ?? [] as $s) {
                    $add($s['label'] ?? null);
                }
                break;
            case 'stats':
                // Group names beside the boxes, category names on a pie or dot plot.
                foreach ([...($f['groups'] ?? []), ...($f['cats'] ?? [])] as $x) {
                    $add($x['label'] ?? null);
                }
                break;
            case 'circuit':
                foreach ([...($f['main'] ?? []), ...array_merge(...array_values($f['branches'] ?? [[]])), ...($f['meters'] ?? [])] as $p) {
                    $add($p['label'] ?? null);
                }
                break;
            case 'solid':
                array_map($add, array_values($f['labels'] ?? []));
                break;
        }

        return $out;
    }

    /** What the figure-only call is told about the marks it left out. */
    public static function note(array $missing, ?array $figure): string
    {
        $list = implode(', ', $missing);
        $kind = $figure['kind'] ?? null;

        return 'The question points at '.$list.' on its figure, but the figure does not show '
            .(count($missing) > 1 ? 'them' : 'it').' (or shows it in more than one place). Draw the figure so that each of these is '
            .'on it exactly once, as written, at the place the question means'
            .($kind === 'map' || $kind === null ? ' – on a map: the region marked through "numbered" with that number, or a '
                .'marker of kind "point" labelled with it at that place (a mountain range, lowland, lake, river, city), '
                .'with no names printed that give the answer away' : '')
            .'; a point the question names is a point with that name. Keep everything else the question needs.';
    }

    /** Cyrillic capitals that look like Latin ones count as the same letter. */
    private static function norm(string $label): string
    {
        return strtr(trim($label), ['А' => 'A', 'В' => 'B', 'С' => 'C', 'Е' => 'E', 'Н' => 'H', 'К' => 'K', 'М' => 'M', 'О' => 'O', 'Р' => 'P', 'Т' => 'T', 'Х' => 'X']);
    }
}
