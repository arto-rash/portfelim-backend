<?php

namespace App\Support;

/**
 * Astronomy, as the frontend draws it (lib/figures/astro.ts, solar.ts,
 * moon.ts, earth.ts, sky.ts, kepler.ts): what each drawing shows in words
 * for the answer judge, and the one number its question asks, worked out the
 * same way — day length from cos H = −tg φ·tg δ, time zones at 15° an hour,
 * star trails at 15° an hour, a culmination at h = 90° − φ + δ, a = (r_p +
 * r_a)/2, e = (r_a − r_p)/(r_a + r_p), T² / a³ the same round one star.
 */
final class Astro
{
    public const KINDS = ['solar', 'moon', 'earth', 'sky', 'kepler'];

    /** The eight planets from the Sun: a (AU), T (years), diameter (km). */
    public const PLANETS = [
        ['id' => 'mercury', 'name' => 'Mercury', 'a' => 0.387, 'T' => 0.241, 'd' => 4879],
        ['id' => 'venus', 'name' => 'Venus', 'a' => 0.723, 'T' => 0.615, 'd' => 12104],
        ['id' => 'earth', 'name' => 'Earth', 'a' => 1.0, 'T' => 1.0, 'd' => 12756],
        ['id' => 'mars', 'name' => 'Mars', 'a' => 1.524, 'T' => 1.881, 'd' => 6792],
        ['id' => 'jupiter', 'name' => 'Jupiter', 'a' => 5.203, 'T' => 11.86, 'd' => 142984],
        ['id' => 'saturn', 'name' => 'Saturn', 'a' => 9.537, 'T' => 29.45, 'd' => 120536],
        ['id' => 'uranus', 'name' => 'Uranus', 'a' => 19.19, 'T' => 84.02, 'd' => 51118],
        ['id' => 'neptune', 'name' => 'Neptune', 'a' => 30.07, 'T' => 164.8, 'd' => 49528],
    ];

    public const PHASES = ['new moon', 'waxing crescent', 'first quarter', 'waxing gibbous', 'full moon', 'waning gibbous', 'last quarter', 'waning crescent'];

    public const SEASON_POINTS = ['22 June (summer solstice)', '23 September (autumn equinox)', '22 December (winter solstice)', '21 March (spring equinox)'];

    private const TILT = 23.44;

    /** What each kind's question may ask (its "unknown"). */
    public const UNKNOWNS = [
        'earth' => ['day', 'night', 'time', 'dt'],
        'sky' => ['angle', 'hours', 'h', 'phi', 'delta', 'pole'],
        'kepler' => ['a', 'e', 'rp', 'ra', 'ratio', 'T2', 'a2'],
    ];

    /**
     * The drawing in words, the number asked (or null), and the givens a
     * question must state for that number to be checked against its key.
     * Times on a clock and day lengths are never checked: "14 saat 51 dəq"
     * and "18:30" are not one number.
     *
     * @return array{value: ?float, words: string, givens: list<float>}
     */
    public static function facts(array $f): array
    {
        $uk = (string) ($f['unknown'] ?? '');

        return match ($f['kind'] ?? null) {
            'solar' => self::solar($f),
            'moon' => self::moon($f),
            'earth' => self::earth($f, $uk),
            'sky' => self::sky($f, $uk),
            'kepler' => self::kepler($f, $uk),
            default => ['value' => null, 'words' => '', 'givens' => []],
        };
    }

    private static function solar(array $f): array
    {
        $mark = is_int($f['mark'] ?? null) && $f['mark'] >= 1 && $f['mark'] <= 8 ? $f['mark'] : null;
        $order = implode(', ', array_map(fn ($p, $k) => ($k + 1).' '.$p['name'], self::PLANETS, array_keys(self::PLANETS)));
        $view = ($f['view'] ?? 'orbits') === 'sizes' ? 'their discs side by side to true scale' : 'on their orbits round the Sun, distances to a log scale';
        $words = "The eight planets {$view}, in order from the Sun: {$order}.";
        if ($mark !== null) {
            $words .= ' The planet marked "?" is number '.$mark.' from the Sun: '.self::PLANETS[$mark - 1]['name'].'.';
        }
        if (($f['labels'] ?? 'names') === 'numbers') {
            $words .= ' The planets are numbered, not named.';
        }

        return ['value' => null, 'words' => $words, 'givens' => []];
    }

    private static function moon(array $f): array
    {
        if (($f['setup'] ?? 'phases') === 'eclipse') {
            $lunar = ($f['eclipse'] ?? 'solar') === 'lunar';
            $words = $lunar
                ? 'A lunar eclipse: the Sun, the Earth, the Moon in a line, the Moon inside the Earth\'s umbra (A), the penumbra (B) round it; it is full moon.'
                : 'A solar eclipse: the Sun, the Moon, the Earth in a line; the Moon\'s umbra (A) touches the Earth – a total eclipse there – and its penumbra (B) gives a partial one round it; it is new moon.';

            return ['value' => null, 'words' => $words.(! empty($f['ask']) ? ' The eclipse\'s name is not written (asked).' : ''), 'givens' => []];
        }
        $mark = is_int($f['mark'] ?? null) && $f['mark'] >= 1 && $f['mark'] <= 8 ? $f['mark'] : null;
        $words = 'The Moon at eight numbered places round the Earth, sunlight from the right; place 1 is between the Earth and the Sun and the Moon goes round counterclockwise: '
            .implode(', ', array_map(fn ($p, $k) => ($k + 1).' '.$p, self::PHASES, array_keys(self::PHASES))).'.';
        if ($mark !== null) {
            $words .= " The Moon at place {$mark} is asked: ".self::PHASES[$mark - 1].', '.round(100 * (1 - cos(deg2rad(($mark - 1) * 45))) / 2).'% of its disc lit.';
        }

        return ['value' => null, 'words' => $words, 'givens' => []];
    }

    private static function earth(array $f, string $uk): array
    {
        $setup = $f['setup'] ?? 'seasons';
        if ($setup === 'daynight') {
            $lat = max(-90, min(90, (float) ($f['lat'] ?? 40)));
            $dec = ['june' => self::TILT, 'december' => -self::TILT, 'equinox' => 0][$f['date'] ?? 'june'] ?? self::TILT;
            $day = self::dayLength($lat, $dec);
            $words = sprintf('The Earth lit from the right on %s (the Sun\'s declination %+.2f°); the parallel at latitude %s° split into its day and night parts: the day lasts %.2f h, the night %.2f h.',
                ['june' => '22 June', 'december' => '22 December', 'equinox' => 'an equinox'][$f['date'] ?? 'june'] ?? '22 June', $dec, self::n($lat), $day, 24 - $day);

            return ['value' => null, 'words' => $words, 'givens' => []];
        }
        if ($setup === 'zones') {
            [$a, $b, $t] = [(float) ($f['lonA'] ?? 50), (float) ($f['lonB'] ?? 0), (float) ($f['time'] ?? 12)];
            $zone = ($f['rule'] ?? 'local') === 'zone';
            $dt = $zone ? round($b / 15) - round($a / 15) : ($b - $a) / 15;
            $tb = fmod(fmod($t + $dt, 24) + 24, 24);
            $words = sprintf('Two places on a strip of meridians: %s at %s, %s at %s (+ east); the clock at A shows %s, so by %s the clock at B shows %s, a difference of %s h.',
                $f['nameA'] ?? 'A', self::lon($a), $f['nameB'] ?? 'B', self::lon($b), self::clock($t), $zone ? 'zone time (whole hours, zone = longitude / 15 rounded)' : 'local time (15° of longitude an hour)', self::clock($tb), self::n($dt));

            // The hours between them is one number; a clock's time is not checked.
            return ['value' => $uk === 'dt' ? $dt : null, 'words' => $words, 'givens' => $uk === 'dt' ? [abs($a), abs($b)] : []];
        }
        $mark = is_int($f['mark'] ?? null) && $f['mark'] >= 1 && $f['mark'] <= 4 ? $f['mark'] : null;
        $words = 'The Earth on its orbit round the Sun, its axis tilted 23.5° the same way all year: on the left 22 June (the north tilted to the Sun: summer there), in front 23 September, on the right 22 December, behind 21 March.';
        if ($mark !== null) {
            $words .= ' The Earth marked "?" is at '.self::SEASON_POINTS[$mark - 1].'.';
        }

        return ['value' => null, 'words' => $words, 'givens' => []];
    }

    private static function sky(array $f, string $uk): array
    {
        $setup = $f['setup'] ?? 'dipper';
        if ($setup === 'trails') {
            $hours = (float) ($f['hours'] ?? 0) > 0 ? (float) $f['hours'] : 3.0;
            $words = sprintf('Star trails round Polaris: the camera open %s h, each trail an arc of %s° (15° an hour).', self::n($hours), self::n(15 * $hours));
            $value = ['angle' => 15 * $hours, 'hours' => $hours][$uk] ?? null;

            return ['value' => $value, 'words' => $words, 'givens' => $uk === 'angle' ? [$hours] : ($uk === 'hours' ? [15 * $hours] : [])];
        }
        if ($setup === 'sphere') {
            $lat = max(0, min(90, (float) ($f['lat'] ?? 40)));
            $dec = max(-90, min(90, (float) ($f['dec'] ?? 20)));
            $upper = $dec <= $lat ? 90 - $lat + $dec : 90 + $lat - $dec;
            $lower = $lat + $dec - 90;
            $words = sprintf('The celestial sphere for latitude φ = %s°: the pole P %s° above the north point, a star of declination δ = %s° culminating at h = %s° %s.%s',
                self::n($lat), self::n($lat), self::n($dec), self::n($upper), $dec <= $lat ? 'above the south point (h = 90° − φ + δ)' : 'north of the zenith (h = 90° + φ − δ)',
                $lower > 0 ? ' It never sets (circumpolar).' : ($upper < 0 ? ' It never rises here.' : ''));
            $value = ['h' => $upper, 'phi' => $lat, 'delta' => $dec, 'pole' => $lat][$uk] ?? null;
            $givens = match ($uk) {
                'h' => [abs($lat), abs($dec)], 'phi' => [abs($upper), abs($dec)], 'delta' => [abs($upper), abs($lat)], default => [],
            };

            return ['value' => $value, 'words' => $words, 'givens' => $givens];
        }
        $words = 'The northern sky round Polaris, as seen facing north: the Big Dipper (Ursa Major) whose pointer stars Merak and Dubhe lead on to Polaris, the Little Dipper (Ursa Minor) with Polaris at the end of its handle, and Cassiopeia on the other side of the pole.';

        return ['value' => null, 'words' => $words.(! empty($f['ask']) ? ' Polaris is drawn "?" (asked).' : ''), 'givens' => []];
    }

    private static function kepler(array $f, string $uk): array
    {
        $setup = $f['setup'] ?? 'orbit';
        if ($setup === 'third') {
            $a1 = (float) ($f['a1'] ?? 0) > 0 ? (float) $f['a1'] : 1.0;
            $t1 = (float) ($f['t1'] ?? 0) > 0 ? (float) $f['t1'] : 1.0;
            $k = $t1 * $t1 / ($a1 ** 3);
            if ($uk === 'a2') {
                $t2 = (float) ($f['t2'] ?? 0) > 0 ? (float) $f['t2'] : 11.86;
                $a2 = ($t2 * $t2 / $k) ** (1 / 3);
            } else {
                $a2 = (float) ($f['a2'] ?? 0) > 0 ? (float) $f['a2'] : 5.2;
                $t2 = sqrt($k * $a2 ** 3);
            }
            $names = array_values((array) ($f['names'] ?? []));
            $words = sprintf('Two bodies round one star, T²/a³ the same for both: %s at a₁ = %s AU with T₁ = %s years; %s at a₂ = %s AU with T₂ = %s years.',
                $names[0] ?? 'body 1', self::n($a1), self::n($t1), $names[1] ?? 'body 2', self::n($a2), self::n($t2));
            $value = ['T2' => $t2, 'a2' => $a2][$uk] ?? null;

            return ['value' => $value, 'words' => $words, 'givens' => $uk === 'T2' ? [$a2] : ($uk === 'a2' ? [$t2] : [])];
        }
        if ($setup === 'areas') {
            $e = max(0, min(0.9, (float) ($f['e'] ?? 0.6)));
            $ratio = (1 + $e) / (1 - $e);
            $words = sprintf('An orbit of eccentricity %s with two shaded sectors swept in the same time (equal areas): wide and short at perihelion, long and thin at aphelion; the speed at perihelion is %s times that at aphelion ((1 + e)/(1 − e)).', self::n($e), self::n($ratio));

            return ['value' => $uk === 'ratio' ? $ratio : null, 'words' => $words, 'givens' => $uk === 'ratio' ? [$e] : []];
        }
        $rp = (float) ($f['rp'] ?? 0) > 0 ? (float) $f['rp'] : 0.983;
        $ra = (float) ($f['ra'] ?? 0) > 0 ? (float) $f['ra'] : 1.017;
        if ($rp > $ra) {
            [$rp, $ra] = [$ra, $rp];
        }
        $a = ($rp + $ra) / 2;
        $e = ($ra - $rp) / ($ra + $rp);
        $unit = ($f['unit'] ?? 'au') === 'mkm' ? 'million km' : 'AU';
        $words = sprintf('An elliptical orbit with the Sun at a focus: perihelion distance r_p = %s %s, aphelion distance r_a = %s %s, so a = %s %s and e = %s.', self::n($rp), $unit, self::n($ra), $unit, self::n($a), $unit, self::n($e));
        $value = ['a' => $a, 'e' => $e, 'rp' => $rp, 'ra' => $ra][$uk] ?? null;
        $givens = match ($uk) {
            'a', 'e' => [$rp, $ra], 'rp' => [$a, $ra], 'ra' => [$a, $rp], default => [],
        };

        return ['value' => $value, 'words' => $words, 'givens' => $givens];
    }

    /** Hours of daylight at a latitude when the Sun's declination is $dec (degrees). */
    public static function dayLength(float $lat, float $dec): float
    {
        if (abs($lat) >= 90) {
            return $dec == 0 ? 12.0 : ($lat * $dec > 0 ? 24.0 : 0.0);
        }
        $c = -tan(deg2rad($lat)) * tan(deg2rad($dec));

        return 2 * rad2deg(acos(max(-1, min(1, $c)))) / 15;
    }

    private static function lon(float $deg): string
    {
        return abs($deg) < 1e-9 ? '0°' : self::n(abs($deg)).'° '.($deg > 0 ? 'E' : 'W');
    }

    private static function clock(float $hours): string
    {
        $m = (int) round(fmod(fmod($hours, 24) + 24, 24) * 60) % 1440;

        return sprintf('%d:%02d', intdiv($m, 60), $m % 60);
    }

    private static function n(float $x): string
    {
        return rtrim(rtrim(number_format($x, 3, '.', ''), '0'), '.');
    }
}
