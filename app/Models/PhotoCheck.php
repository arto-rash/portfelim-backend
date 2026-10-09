<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A batch of photographed papers: for one of the teacher's tests, or for a test made elsewhere. */
#[Fillable(['user_id', 'question_set_id', 'quiz_id', 'title'])]
class PhotoCheck extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The Jabish test the papers are of — null for a test made elsewhere (graded by the AI's own knowledge). */
    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }

    /** Where a Jabish test's papers land as submissions (a quiz marked `photo`). */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function papers(): HasMany
    {
        return $this->hasMany(PhotoPaper::class);
    }
}
