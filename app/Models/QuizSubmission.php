<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quiz_id',
    'user_id',
    'question_set_id',
    'token',
    'student_name',
    'answers',
    'grades',
    'ai_grades',
    'ai_feedback',
    'ai_grade_status',
    'score',
    'max_score',
    'submitted_at',
    'layout',
    'integrity',
    'device',
    'answer_sheet_id',
    'scan_path',
    'scan_read',
])]
class QuizSubmission extends Model
{
    public const AI_QUEUED = 'queued';

    public const AI_DONE = 'done';

    public const AI_FAILED = 'failed';

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'grades' => 'array',
            'ai_grades' => 'array',
            'ai_feedback' => 'array',
            'score' => 'float',
            'max_score' => 'integer',
            'submitted_at' => 'datetime',
            'layout' => 'array',
            'integrity' => 'array',
            'scan_read' => 'array',
        ];
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    /** The logged-in account that took the quiz, if any (anonymous = null). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }

    /**
     * The grade that counts per open question: the teacher's when set,
     * otherwise the AI's suggestion. Teacher always wins.
     *
     * @return array<int|string, float>
     */
    public function effectiveGrades(): array
    {
        // JSON keys arrive as strings; normalize to int keys.
        $normalize = fn (array $grades) => collect($grades)
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();

        return $normalize($this->grades ?? []) + $normalize($this->ai_grades ?? []);
    }

    /** Every open question has an effective grade (questionSet must be loaded). */
    public function isFullyGraded(): bool
    {
        $grades = $this->effectiveGrades();

        return $this->questionSet->questions
            ->where('type', 'open')
            ->every(fn ($q) => array_key_exists($q->id, $grades));
    }

    /**
     * Combined score = MCQ auto + effective open points, and the full max
     * (questionSet.questions must be loaded).
     */
    public function totals(): array
    {
        $grades = $this->effectiveGrades();
        $open = $this->questionSet->questions->where('type', 'open');

        $openMax = 0;
        $openAwarded = 0.0;
        foreach ($open as $q) {
            $openMax += $q->points;
            $openAwarded += (float) ($grades[$q->id] ?? 0);
        }

        return [
            'total' => round($this->score + $openAwarded, 2),
            'total_max' => $this->max_score + $openMax,
            'fully_graded' => $this->isFullyGraded(),
        ];
    }
}
