<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Pivot row: one grade slug a teacher covers ('1'..'11' or 'universitet'). */
#[Fillable(['teacher_profile_id', 'grade'])]
class TeacherProfileGrade extends Model
{
    protected $table = 'teacher_profile_grade';

    public $timestamps = false;
}
