<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Pivot row: one language slug a teacher can teach in. */
#[Fillable(['teacher_profile_id', 'language'])]
class TeacherProfileLanguage extends Model
{
    protected $table = 'teacher_profile_language';

    public $timestamps = false;
}
