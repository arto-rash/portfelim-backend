<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'question_set_id',
    'type',
    'position',
    'prompt',
    'options',
    'answer',
    'explanation',
    'points',
])]
class Question extends Model
{
    public const TYPE_MCQ = 'mcq';

    public const TYPE_OPEN = 'open';

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'position' => 'integer',
            'points' => 'integer',
        ];
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }
}
