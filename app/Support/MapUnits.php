<?php

namespace App\Support;

/**
 * The places a map figure can show (resources/maps/units.json, written by
 * the frontend's scripts/build-maps.mts with the map data itself): named
 * areas, countries by their two-letter code, and for some countries their
 * regions — each with its name in Azerbaijani, Russian and English.
 *
 * FigureSpec checks a map's ids against them; the AI names places, which
 * are matched here to ids.
 */
class MapUnits
{
    /** @var array{areas: array<string, array<string, string>>, countries: array<string, array<string, string>>, regions: array<string, array<string, array<string, string>>>}|null */
    private static ?array $data = null;

    /** @return array{areas: array<string, array<string, string>>, countries: array<string, array<string, string>>, regions: array<string, array<string, array<string, string>>>} */
    private static function data(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(resource_path('maps/units.json')), true);
    }

    public static function isArea(string $area): bool
    {
        return isset(self::data()['areas'][$area]) || isset(self::data()['countries'][$area]);
    }

    /**
     * The detail a map of this area can have: "regions" (a country's
     * regions), "economic" (Azerbaijan's economic regions), else "countries".
     */
    public static function detail(string $area, mixed $detail): string
    {
        return match ($detail) {
            'regions' => isset(self::data()['regions'][$area]) ? 'regions' : 'countries',
            'economic' => isset(self::data()['regions'][$area.'-economic']) ? 'economic' : 'countries',
            default => 'countries',
        };
    }

    /**
     * The units a map of this area is made of, by id: a country's regions
     * (or groups of them), else every country (a map of Europe still shows
     * its neighbours).
     *
     * @return array<string, array<string, string>>
     */
    public static function units(string $area, string $detail): array
    {
        return match (self::detail($area, $detail)) {
            'regions' => self::data()['regions'][$area],
            'economic' => self::data()['regions'][$area.'-economic'],
            default => self::data()['countries'],
        };
    }

    /** The id of the place a name means, among a map's units — in any of the three languages, however it is spelled or cased. */
    public static function find(string $name, string $area, string $detail): ?string
    {
        $units = self::units($area, $detail);
        if (isset($units[$name])) {
            return $name;
        }
        // As written first ("Şəki rayonu" is the district, not the city), then loosely.
        $exact = mb_strtolower(trim($name));
        foreach ($units as $id => $names) {
            foreach ($names as $n) {
                if (mb_strtolower($n) === $exact) {
                    return $id;
                }
            }
        }
        $want = self::fold($name);
        if ($want === '') {
            return null;
        }
        foreach ($units as $id => $names) {
            foreach ($names as $n) {
                if (self::fold($n) === $want) {
                    return $id;
                }
            }
        }

        return null;
    }

    /** An area's id from its name or code ("Avropa", "europe", "Azərbaycan", "AZ"). */
    public static function findArea(string $name): ?string
    {
        if (self::isArea($name)) {
            return $name;
        }
        if (self::isArea(strtoupper($name))) {
            return strtoupper($name);
        }
        $want = self::fold($name);
        foreach (['areas', 'countries'] as $kind) {
            foreach (self::data()[$kind] as $id => $names) {
                foreach ($names as $n) {
                    if (self::fold($n) === $want) {
                        return $id;
                    }
                }
            }
        }

        return null;
    }

    /**
     * A name reduced to compare: lower case, Azerbaijani and Turkish letters
     * as their Latin bases, the kind of place dropped however many are
     * stacked ("Şəki rayonu" = "seki"; "Naxçıvan Muxtar Respublikası iqtisadi
     * rayonu" = "naxcivan"; "Rusiya Federasiyası" = "rusiya").
     */
    private static function fold(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = strtr($s, ['ə' => 'e', 'ı' => 'i', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'ö' => 'o', 'ü' => 'u', 'i̇' => 'i', 'ё' => 'е']);
        $kinds = 'iqtisadi rayonu|muxtar respublikasi|respublikasi|federasiyasi|kralligi|rayonu|seheri|vilayeti|economic region|autonomous republic|republic|federation|district|rayon|province|oblast|region'
            .'|экономический район|автономная республика|республика|федерация|район|область|край';
        do {
            $before = $s;
            $s = trim((string) preg_replace('/\s+('.$kinds.')$/u', '', $s));
        } while ($s !== $before);
        $s = (string) preg_replace('/^(республика|respublikası|republic of)\s+/u', '', $s);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
    }
}
