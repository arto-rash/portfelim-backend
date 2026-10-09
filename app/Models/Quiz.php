<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id', 'group_id', 'classroom_id', 'kind', 'title', 'code',
    'password_required', 'is_open', 'opens_at', 'expires_at', 'duration_minutes',
    'show_results', 'ai_grading', 'shuffle_options', 'shuffle_questions', 'one_attempt', 'fullscreen', 'paper',
])]
class Quiz extends Model
{
    public const KIND_EXAM = 'exam';

    public const KIND_HOMEWORK = 'homework';

    protected function casts(): array
    {
        return [
            'is_open' => 'boolean',
            'password_required' => 'boolean',
            'show_results' => 'boolean',
            'ai_grading' => 'boolean',
            'shuffle_options' => 'boolean',
            'shuffle_questions' => 'boolean',
            'one_attempt' => 'boolean',
            'fullscreen' => 'boolean',
            'paper' => 'boolean',
            'opens_at' => 'datetime',
            'expires_at' => 'datetime',
            'duration_minutes' => 'integer',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Scheduled start not reached yet. */
    public function isNotYetOpen(): bool
    {
        return $this->opens_at !== null && $this->opens_at->isFuture();
    }

    /** Open to students = explicitly open, past any scheduled start, not expired. */
    public function isLive(): bool
    {
        return $this->is_open && ! $this->isNotYetOpen() && ! $this->isExpired();
    }

    /** Shared to a class (members only) rather than a public link. */
    public function isClassShare(): bool
    {
        return $this->classroom_id !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /** A paper exam's printed answer sheets. */
    public function sheets(): HasMany
    {
        return $this->hasMany(AnswerSheet::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(QuizSubmission::class);
    }
}
