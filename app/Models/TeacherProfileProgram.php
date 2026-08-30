<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Pivot row: one preparation program a teacher coaches for. */
#[Fillable(['teacher_profile_id', 'program'])]
class TeacherProfileProgram extends Model
{
    protected $table = 'teacher_profile_program';

    public $timestamps = false;
}
