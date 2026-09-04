<?php

namespace App\Services\Analytics;

use Illuminate\Http\Request;

/**
 * Who is the client behind an analytics hit.
 *
 * Hits are relayed by each Next.js site's /api/pulse route, so as far as
 * Laravel can see every visitor arrives from Vercel's egress address. The
 * relay forwards the real IP and Vercel's geo headers, and those are
 * believed only when it also presents the shared secret — otherwise a
 * browser could POST here directly and claim any address. This is the one
 * definition of "the client", shared by ingest and the rate limiter so the
 * two never disagree.
 */
final class ClientResolver
{
    /**
     * @return array{ip: string, country: ?string, region: ?string, city: ?string, trusted: bool}
     */
    public static function resolve(Request $request): array
    {
        $secret = (string) config('analytics.secret', '');
        $presented = (string) $request->header('X-Analytics-Secret', '');
        $trusted = $secret !== '' && hash_equals($secret, $presented);

        if (! $trusted) {
            return [
                'ip' => (string) $request->ip(),
                'country' => null,
                'region' => null,
                'city' => null,
                'trusted' => false,
            ];
        }

        $ip = trim((string) $request->header('X-Analytics-Ip', ''));
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = (string) $request->ip();
        }

        $country = strtoupper(trim((string) $request->header('X-Analytics-Country', '')));

        return [
            'ip' => $ip,
            'country' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null,
            'region' => self::text($request->header('X-Analytics-Region'), 64),
            'city' => self::text($request->header('X-Analytics-City'), 64),
            'trusted' => true,
        ];
    }

    /**
     * Header values can only carry bytes, so the relay percent-encodes any
     * city or region that is not plain ASCII — "Bakı" is the everyday case.
     * Decoding is a no-op for values that arrived plain.
     */
    private static function text(?string $value, int $max): ?string
    {
        $value = trim(rawurldecode((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
