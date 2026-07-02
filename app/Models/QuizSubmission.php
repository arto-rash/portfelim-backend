<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quiz_id',
    'user_id',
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

    /** The logged-in account that took the quiz, if any (anonymous = null). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }

    /** Every open question has a teacher-awarded grade (questionSet must be loaded). */
    public function isFullyGraded(): bool
    {
        $grades = $this->grades ?? [];

        return $this->questionSet->questions
            ->where('type', 'open')
            ->every(fn ($q) => array_key_exists($q->id, $grades));
    }
}
