<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'source',
    'subject_key',
    'grade',
    'type',
    'prompt',
    'options',
    'answer',
    'topic',
])]
class ExemplarQuestion extends Model
{
    protected function casts(): array
    {
        return [
            'grade' => 'integer',
            'options' => 'array',
        ];
    }
}
