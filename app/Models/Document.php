<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'user_id',
    'title',
    'kind',
    'source_url',
    'question_set_id',
    'path',
    'original_name',
    'mime_type',
    'size',
    'extracted_text',
    'is_global',
])]
class Document extends Model
{
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'is_global' => 'boolean',
        ];
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    public function isUrl(): bool
    {
        return $this->kind === 'url';
    }

    /** True when the model only contributes extracted text (docx/pptx/url), not a binary the AI reads directly. */
    public function isTextResource(): bool
    {
        return ! $this->isImage() && ! $this->isPdf() && ! empty($this->extracted_text);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questionSets(): BelongsToMany
    {
        return $this->belongsToMany(QuestionSet::class, 'question_set_document');
    }
}
