<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Pivot row: one subject slug a teacher teaches. */
#[Fillable(['teacher_profile_id', 'subject'])]
class TeacherProfileSubject extends Model
{
    protected $table = 'teacher_profile_subject';

    public $timestamps = false;
}
