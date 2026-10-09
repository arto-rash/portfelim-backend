<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Languages the application supports. The first entry is the default.
     *
     * @var array<int, string>
     */
    private const SUPPORTED = ['az', 'ru', 'en'];

    /**
     * Set the application locale from the Accept-Language request header.
     *
     * Takes the first language tag (e.g. "ru-RU" => "ru"); if it is one of the
     * supported locales it is applied, otherwise the default "az" is used.
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::localeFor($request));

        return $next($request);
    }

    /** The supported language a request asks for, else "az". */
    public static function localeFor(Request $request): string
    {
        $header = $request->header('Accept-Language');

        if (is_string($header) && $header !== '') {
            $tag = strtolower(trim(explode(',', $header)[0]));
            $primary = explode('-', $tag)[0];

            if (in_array($primary, self::SUPPORTED, true)) {
                return $primary;
            }
        }

        return self::SUPPORTED[0];
    }
}
