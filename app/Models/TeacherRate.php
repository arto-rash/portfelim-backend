<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One rate per teaching mode, in the teacher's own unit.
 *
 * The row existing IS the teacher offering that mode, so there's no separate
 * enabled flag: deleting the rate withdraws the mode.
 *
 * `unit` is how the teacher actually sells — hour, lesson (with a duration)
 * or month (an abonement: N lessons of a given duration). `hourly_azn` is
 * the normalized equivalent, derived on save; every comparison in the
 * product (price filter, cheapest sort, "from" figures) runs on it, so a
 * 100 AZN/ay abonement and a 25 AZN/saat rate rank honestly against each
 * other.
 */
#[Fillable(['teacher_profile_id', 'mode', 'unit', 'price_azn', 'duration_minutes', 'lessons_per_month'])]
class TeacherRate extends Model
{
    public const UNITS = ['hour', 'lesson', 'month'];

    protected function casts(): array
    {
        return [
            'price_azn' => 'decimal:2',
            'hourly_azn' => 'decimal:2',
            'duration_minutes' => 'integer',
            'lessons_per_month' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (TeacherRate $rate) {
            $rate->hourly_azn = $rate->computeHourly();
        });
    }

    /** The per-hour equivalent of this rate, whatever its unit. */
    public function computeHourly(): float
    {
        $price = (float) $this->price_azn;

        $hours = match ($this->unit) {
            'lesson' => max(1, (int) $this->duration_minutes) / 60,
            'month' => max(1, (int) $this->lessons_per_month) * max(1, (int) $this->duration_minutes) / 60,
            default => 1.0,
        };

        return round($price / $hours, 2);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(TeacherProfile::class, 'teacher_profile_id');
    }
}
