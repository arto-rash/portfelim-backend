<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One printed answer sheet of a paper exam: its code (in its QR code), its
 * variant, its number in the pile, and the student's name when it was
 * printed for one. Reading it back makes (or replaces) a submission.
 */
#[Fillable(['quiz_id', 'question_set_id', 'code', 'number', 'student_name'])]
class AnswerSheet extends Model
{
    /** Easy to read off a damaged print: no 0/O, 1/I. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /** What the QR code on page `page` says. */
    public function qrText(int $page): string
    {
        return "JB1:{$this->code}:{$page}";
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }

    public function submission(): HasOne
    {
        return $this->hasOne(QuizSubmission::class);
    }
}
