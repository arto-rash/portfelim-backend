<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'user_id',
    'organization_id',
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
        // Fall back to the file extension — some servers report uploads as
        // application/octet-stream, which would otherwise hide the file from the AI.
        return str_starts_with((string) $this->mime_type, 'image/')
            || (bool) preg_match('/\.(jpe?g|png|gif|webp|heic|heif|bmp)$/i', (string) $this->original_name);
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf'
            || str_ends_with(strtolower((string) $this->original_name), '.pdf');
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
