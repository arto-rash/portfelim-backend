<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Pivot row: one part of the day a teacher is available. */
#[Fillable(['teacher_profile_id', 'daypart'])]
class TeacherProfileDaypart extends Model
{
    protected $table = 'teacher_profile_daypart';

    public $timestamps = false;
}
