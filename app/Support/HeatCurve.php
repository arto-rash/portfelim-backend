<?php

namespace App\Support;

/**
 * A heating or cooling curve (frontend lib/figures/heating.ts): the
 * temperature against time through corner points; a flat piece is a change
 * of state. A question naming one (melting, boiling; condensing, freezing)
 * and asking its temperature or how long it lasts is answered off it.
 */
final class HeatCurve
{
    /** Changes of state, by the words the books use (az, ru, en), and whether they happen while heating. */
    private const STATES = [
        'melt' => ['/ərimə|erime|əriyir|плавлени|плавит|плавл|melting|melts/iu', true],
        'boil' => ['/qaynama|qaynayır|buxarlanma|кипени|кипит|boiling|boils/iu', true],
        'condense' => ['/kondensasiya|kondensləşmə|конденсац|condens/iu', false],
        'freeze' => ['/bərkimə|kristallaşma|donma|кристаллизац|отвердев|затвердев|freez|solidif/iu', false],
    ];

    /** A question about how long, not how hot. */
    private const DURATION = '/müddət|neçə\s+dəqiqə|nə\s+qədər\s+vaxt|vaxt\s+(ərzində|davam)|сколько\s+(времени|минут)|длил|продолжал|how\s+long|how\s+many\s+minutes/iu';

    /** @return list<array{from: float, to: float, temp: float}> */
    public static function plateaus(array $figure): array
    {
        $pts = array_values(array_filter((array) ($figure['points'] ?? []), fn ($p) => is_array($p) && count($p) >= 2));
        $out = [];
        for ($i = 1; $i < count($pts); $i++) {
            if (abs((float) $pts[$i][1] - (float) $pts[$i - 1][1]) < 1e-9) {
                $out[] = ['from' => (float) $pts[$i - 1][0], 'to' => (float) $pts[$i][0], 'temp' => (float) $pts[$i][1]];
            }
        }

        return $out;
    }

    public static function heats(array $figure): bool
    {
        $pts = array_values((array) ($figure['points'] ?? []));

        return $pts !== [] && (float) end($pts)[1] >= (float) $pts[0][1];
    }

    /**
     * The temperature or duration of the one change of state a question
     * asks about, read off the curve; null when it asks about none, several,
     * or one the curve does not show.
     */
    public static function asked(array $figure, string $prompt): ?float
    {
        if (($figure['kind'] ?? null) !== 'heating') {
            return null;
        }
        $named = array_keys(array_filter(self::STATES, fn ($s) => preg_match($s[0], $prompt) === 1));
        if (count($named) !== 1) {
            return null;
        }
        [, $whileHeating] = self::STATES[$named[0]];
        $flat = self::plateaus($figure);
        if ($flat === [] || self::heats($figure) !== $whileHeating) {
            return null;
        }
        // Heating: melting comes first, boiling last; cooling: condensing first, freezing last.
        $p = in_array($named[0], ['melt', 'condense'], true) ? $flat[0] : end($flat);

        return preg_match(self::DURATION, $prompt) ? $p['to'] - $p['from'] : $p['temp'];
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'heating') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $pts = implode(', ', array_map(fn ($p) => "({$n((float) $p[0])} min; {$n((float) $p[1])} °C)", (array) ($figure['points'] ?? [])));
        $flat = implode('; ', array_map(fn ($p) => "{$n($p['temp'])} °C from {$n($p['from'])} to {$n($p['to'])} min", self::plateaus($figure)));

        return 'A '.(self::heats($figure) ? 'heating' : 'cooling')." curve, temperature against time through {$pts}."
            .($flat !== '' ? " Flat (a change of state): {$flat}." : '');
    }
}
