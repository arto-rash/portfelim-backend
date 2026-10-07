<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Analytics\Reporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The admin "Analytics" section: one report per date range, plus a paged
 * drill-down for any breakdown and the list of UTM-tagged visits.
 */
class AdminAnalyticsController extends Controller
{
    /** How far back a single report may reach. */
    private const MAX_RANGE_DAYS = 366;

    public function index(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'site' => ['nullable', 'string', 'in:all,landing,app'],
        ]);

        [$from, $to] = $this->range($data);

        return response()->json(Reporter::report($from, $to, $data['site'] ?? 'all'));
    }

    public function breakdown(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'dimension' => ['required', 'string', Rule::in(Reporter::DIMENSIONS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'site' => ['nullable', 'string', 'in:all,landing,app'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        [$from, $to] = $this->range($data);

        return response()->json(Reporter::breakdown(
            $data['dimension'],
            $from,
            $to,
            $data['site'] ?? 'all',
            (int) ($data['page'] ?? 1),
        ));
    }

    /** Visits that arrived with a UTM tag, one row each, newest first. */
    public function utmVisits(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'site' => ['nullable', 'string', 'in:all,landing,app'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        [$from, $to] = $this->range($data);

        return response()->json(Reporter::utmVisits($from, $to, $data['site'] ?? 'all', (int) ($data['page'] ?? 1)));
    }

    /**
     * The requested range, defaulting to the last 30 reporting-zone days
     * ending today. Dates are `Y-m-d` strings throughout, which compare
     * correctly as strings.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}
     */
    private function range(array $data): array
    {
        $to = $data['to'] ?? now()->copy()->setTimezone(config('analytics.timezone'))->toDateString();
        $from = $data['from'] ?? Carbon::parse($to)->subDays(29)->toDateString();

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => 'The end date must not be before the start date.']);
        }

        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'The range may span at most '.self::MAX_RANGE_DAYS.' days.']);
        }

        return [$from, $to];
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
