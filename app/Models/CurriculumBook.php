<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'source_id',
    'curriculum',
    'subject_key',
    'grade',
    'title',
    'authors',
    'publisher',
    'isbn',
    'description',
    'topics',
    'ingested_at',
])]
class CurriculumBook extends Model
{
    protected function casts(): array
    {
        return [
            'grade' => 'integer',
            'topics' => 'array',
            'ingested_at' => 'datetime',
        ];
    }

    public function chapters(): HasMany
    {
        return $this->hasMany(CurriculumChapter::class)->orderBy('position');
    }
}
