<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'group_id',
    'variant_number',
    'purpose',
    'title',
    'subject',
    'grade',
    'curriculum',
    'assessment_type',
    'difficulty',
    'blueprint',
    'language',
    'instructions',
    'num_mcq',
    'num_open',
    'status',
    'credits_spent',
    'model_used',
    'error_message',
])]
class QuestionSet extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const PURPOSE_EXAM = 'exam';

    public const PURPOSE_HOMEWORK = 'homework';

    public const ASSESSMENT_TYPES = ['diagnostic', 'formative', 'summative', 'exam_prep', 'homework', 'competition'];

    public const DIFFICULTIES = ['easy', 'medium', 'hard', 'olympiad'];

    protected function casts(): array
    {
        return [
            'num_mcq' => 'integer',
            'num_open' => 'integer',
            'variant_number' => 'integer',
            'credits_spent' => 'integer',
            'blueprint' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class)->orderBy('position');
    }

    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'question_set_document');
    }
}
