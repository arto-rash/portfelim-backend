<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quiz_id',
    'question_set_id',
    'token',
    'student_name',
    'answers',
    'grades',
    'score',
    'max_score',
    'submitted_at',
])]
class QuizSubmission extends Model
{
    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'grades' => 'array',
            'score' => 'integer',
            'max_score' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }
}
