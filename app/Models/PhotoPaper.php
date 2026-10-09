<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's photographed paper and what was read from it.
 *
 * items: one per question, in order —
 *   {n, qid?, type, question, options?, student_answer, correct_answer,
 *    earned, max, confidence, by: "key"|"ai", note}
 * "key" means graded against the test's answer key, "ai" by the AI's own
 * knowledge (a test made elsewhere, or a written answer judged).
 */
#[Fillable(['photo_check_id', 'student_name', 'images', 'status', 'items', 'score', 'max_score', 'model', 'error', 'credits_spent', 'quiz_submission_id'])]
#[Hidden(['images'])]
class PhotoPaper extends Model
{
    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'items' => 'array',
            'score' => 'float',
            'max_score' => 'float',
            'credits_spent' => 'integer',
        ];
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(PhotoCheck::class, 'photo_check_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(QuizSubmission::class, 'quiz_submission_id');
    }
}
