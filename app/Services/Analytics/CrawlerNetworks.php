<?php

namespace App\Services\Analytics;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Networks whose visits are machines, whatever their user agent says.
 *
 * Meta checks every ad's link from its own data centres (Prineville, Fort
 * Worth, Clonee…) with full headless browsers that pass for phones and
 * tablets — the user-agent filter can't tell them from people, and each
 * launch otherwise shows up as a burst of "paid" visits from the US and
 * Ireland. People who tap an ad come from their own connection, never from
 * Meta's network, so dropping its address space loses no one real.
 *
 * Meta's announced prefixes (AS32934), collapsed. Source: RADb, 2026-10-07 —
 * refresh with `whois -h whois.radb.net -- '-i origin AS32934'`.
 */
final class CrawlerNetworks
{
    private const META = [
        '31.13.24.0/21', '31.13.64.0/18', '45.64.40.0/22', '57.141.0.0/20', '57.141.16.0/21',
        '57.141.24.0/23', '57.144.0.0/14', '66.220.144.0/20', '69.63.176.0/20', '69.171.224.0/19',
        '74.119.76.0/22', '102.132.96.0/20', '103.4.96.0/22', '129.134.0.0/16', '147.75.208.0/20',
        '157.240.0.0/16', '163.70.128.0/17', '163.77.128.0/17', '173.252.64.0/18', '179.60.192.0/22',
        '185.60.216.0/22', '185.89.216.0/22', '204.15.20.0/22',
        '2401:db00::/32', '2620:0:1c00::/40', '2803:6080::/29', '2a03:2880::/31',
        '2a03:2887:ff2c::/47', '2a03:83e0::/32', '2a10:f781:10:cee0::/64',
    ];

    public static function isCrawler(string $ip): bool
    {
        return $ip !== '' && IpUtils::checkIp($ip, self::META);
    }
}
