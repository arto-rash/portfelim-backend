<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Analytics\Ingest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The analytics beacon.
 *
 * Public and throttled at the route. The reply is 204 whether or not a row
 * was written — a bot or an admin learns nothing from being dropped, and the
 * relay in front of this (each site's /api/pulse) has already answered the
 * browser anyway. Only a malformed payload gets a 422, so a client bug is
 * visible in development.
 */
class AnalyticsCollectController extends Controller
{
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'site' => ['required', 'string', 'in:landing,app'],
            'event' => ['nullable', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_]*$/'],
            'path' => ['required', 'string', 'max:512', 'starts_with:/'],
            'ref' => ['nullable', 'string', 'max:2048'],
            'sw' => ['nullable', 'integer', 'min:0'],
            'lang' => ['nullable', 'string', 'max:16'],
            'utm_source' => ['nullable', 'string', 'max:100'],
            'utm_medium' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
            // The consenting browser's random ID (jb_vid); never stored as is.
            'vid' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'props' => ['nullable', 'array', 'max:10'],
            'props.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                if (! is_scalar($value)) {
                    $fail("The {$attribute} must be a scalar value.");
                }
            }],
        ]);

        Ingest::record($request, $data);

        return response()->noContent();
    }
}
