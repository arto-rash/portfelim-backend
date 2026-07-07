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

    protected function casts(): array
    {
        return [
            'num_mcq' => 'integer',
            'num_open' => 'integer',
            'variant_number' => 'integer',
            'credits_spent' => 'integer',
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
