<?php

namespace App\Models;

use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable([
    'user_id', 'roster_student_id', 'title', 'notes',
    'starts_at', 'ends_at', 'recurs_weekly', 'recurrence_until',
])]
class Lesson extends Model
{
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'recurs_weekly' => 'boolean',
            'recurrence_until' => 'date',
        ];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(RosterStudent::class, 'roster_student_id');
    }

    /**
     * Expand a teacher's lessons (weekly repeats included) into concrete
     * occurrences within [$from, $to]. Recurrence is virtual: one row per
     * series, stepped in 7-day increments — no materialized occurrence rows.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function occurrencesBetween(User $teacher, Carbon $from, Carbon $to): array
    {
        $lessons = static::query()
            ->where('user_id', $teacher->id)
            ->where('starts_at', '<=', $to)
            ->where(function ($q) use ($from) {
                $q->where('starts_at', '>=', $from)
                    ->orWhere(function ($w) use ($from) {
                        $w->where('recurs_weekly', true)
                            ->where(fn ($u) => $u->whereNull('recurrence_until')
                                ->orWhereDate('recurrence_until', '>=', LocalTime::day($from)));
                    });
            })
            ->with('student:id,name,linked_user_id')
            ->get();

        $occurrences = [];

        foreach ($lessons as $lesson) {
            $start = CarbonImmutable::make($lesson->starts_at);
            $duration = $lesson->starts_at->diffInSeconds($lesson->ends_at);

            // Cap: null-until weekly series are bounded by the window itself.
            $seriesEnd = $lesson->recurs_weekly
                ? ($lesson->recurrence_until
                    // "Until" a date = through that day in Baku, not UTC.
                    ? CarbonImmutable::make(LocalTime::endOfDay($lesson->recurrence_until->toDateString()))->min($to)
                    : CarbonImmutable::make($to))
                : $start;

            // Skip ahead to the first occurrence that can reach the window.
            if ($lesson->recurs_weekly && $start->lt($from)) {
                $weeksBehind = intdiv((int) $start->diffInSeconds($from), 7 * 24 * 3600);
                $start = $start->addWeeks($weeksBehind);
            }

            for ($occStart = $start; $occStart->lte($seriesEnd); $occStart = $occStart->addWeek()) {
                $occEnd = $occStart->addSeconds($duration);

                if ($occEnd->lt($from) || $occStart->gt($to)) {
                    if (! $lesson->recurs_weekly) {
                        break;
                    }

                    continue;
                }

                $occurrences[] = [
                    'lesson_id' => $lesson->id,
                    'title' => $lesson->title,
                    'notes' => $lesson->notes,
                    'student' => [
                        'id' => $lesson->student->id,
                        'name' => $lesson->student->name,
                        'linked_user_id' => $lesson->student->linked_user_id,
                    ],
                    'starts_at' => $occStart->toIso8601String(),
                    'ends_at' => $occEnd->toIso8601String(),
                    'recurs_weekly' => $lesson->recurs_weekly,
                    // Series-level fields so the client can edit without
                    // another fetch (edits always apply to the whole series).
                    'series_starts_at' => $lesson->starts_at->toIso8601String(),
                    'series_ends_at' => $lesson->ends_at->toIso8601String(),
                    'recurrence_until' => $lesson->recurrence_until?->toDateString(),
                ];

                if (! $lesson->recurs_weekly) {
                    break;
                }
            }
        }

        usort($occurrences, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));

        return $occurrences;
    }
}
