<?php

namespace App\Support;

/**
 * Coarse device / browser / OS from a user agent string.
 *
 * Deliberately a handful of ordered checks rather than a parsing library:
 * the reports only need "how many people are on phones" and "is Safari a
 * thing", and a regex list this short is easier to keep honest than a
 * 10,000-line database. Order carries the logic — Edge, Opera and Samsung
 * all say "Chrome", Chrome says "Safari", Android says "Linux".
 */
final class UserAgentParser
{
    /**
     * @return array{device: string, browser: string, os: string}
     */
    public static function parse(string $ua): array
    {
        $has = fn (string $pattern): bool => preg_match('~'.$pattern.'~i', $ua) === 1;

        $os = match (true) {
            $has('Windows NT') => 'Windows',
            $has('iPhone|iPad|iPod') => 'iOS',
            // iPadOS 13+ presents as a Mac; the Mobile token gives it away.
            $has('Macintosh') && $has('Mobile') => 'iOS',
            $has('Android') => 'Android',
            $has('Mac OS X') => 'macOS',
            $has('Linux|X11') => 'Linux',
            default => 'Other',
        };

        $browser = match (true) {
            $has('Edg(A|iOS)?/') => 'Edge',
            $has('YaBrowser') => 'Yandex Browser',
            $has('OPR/|Opera') => 'Opera',
            $has('SamsungBrowser') => 'Samsung Internet',
            $has('Firefox/|FxiOS') => 'Firefox',
            $has('Chrome/|CriOS') => 'Chrome',
            $has('Safari/') => 'Safari',
            default => 'Other',
        };

        $device = match (true) {
            $has('iPad') => 'tablet',
            $has('Android') && ! $has('Mobile') => 'tablet',
            $has('Macintosh') && $has('Mobile') => 'tablet',
            $has('Mobile|iPhone|iPod|Android') => 'mobile',
            default => 'desktop',
        };

        return ['device' => $device, 'browser' => $browser, 'os' => $os];
    }
}
