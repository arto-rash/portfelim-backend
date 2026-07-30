<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hourly rate per teaching mode.
 *
 * The row existing IS the teacher offering that mode, so there's no separate
 * enabled flag: deleting the rate withdraws the mode. Directory cards show the
 * cheapest rate as "from X AZN/hr".
 */
#[Fillable(['teacher_profile_id', 'mode', 'price_azn'])]
class TeacherRate extends Model
{
    protected function casts(): array
    {
        return [
            'price_azn' => 'decimal:2',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(TeacherProfile::class, 'teacher_profile_id');
    }
}
