<?php

namespace App\Support;

/**
 * Keeps crawlers, link previewers and headless browsers out of the counts.
 *
 * A single regex over the user agent covers the bots that actually show up
 * for a site this size. The generic `bot` term is what catches the long
 * tail (Slackbot, Discordbot, robots); the lookbehind spares the Cubot phone
 * brand, the one common false positive. If the list ever needs to be
 * exhaustive, `jaybizzle/crawler-detect` is the drop-in upgrade.
 */
final class BotDetector
{
    private const PATTERN = '~googlebot|bingbot|yandex|baiduspider|duckduckbot|slurp|facebookexternalhit|twitterbot|linkedinbot|whatsapp|telegrambot|applebot|petalbot|semrush|ahrefs|mj12bot|dotbot|bytespider|gptbot|claudebot|ccbot|headlesschrome|lighthouse|vercel-screenshot|phantomjs|selenium|puppeteer|playwright|curl|wget|python-requests|go-http-client|okhttp|java/|libwww|(?<!cu)bot|crawler|spider|crawling~i';

    /** An empty user agent is not a browser either. */
    public static function isBot(string $ua): bool
    {
        $ua = trim($ua);

        return $ua === '' || preg_match(self::PATTERN, $ua) === 1;
    }
}
