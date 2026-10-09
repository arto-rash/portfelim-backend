<?php

namespace App\Models;

use App\Support\SearchText;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'question_set_id',
    'type',
    'position',
    'prompt',
    'passage',
    'figure',
    'options',
    'option_figures',
    'answer',
    'answer_figure',
    'explanation',
    'meta',
    'points',
])]
#[Hidden(['search'])]
class Question extends Model
{
    public const TYPE_MCQ = 'mcq';

    public const TYPE_OPEN = 'open';

    public const TYPE_TRUE_FALSE = 'true_false';

    public const TYPE_FILL_BLANK = 'fill_blank';

    public const TYPE_MATCHING = 'matching';

    public const TYPE_ORDERING = 'ordering';

    public const TYPES = ['mcq', 'open', 'true_false', 'fill_blank', 'matching', 'ordering'];

    /** Types the quiz player grades deterministically (no teacher/AI needed). */
    public const AUTO_GRADED = ['mcq', 'true_false', 'fill_blank', 'matching', 'ordering'];

    /** The bank's search text follows the question (SearchText). */
    protected static function booted(): void
    {
        static::saving(function (Question $q) {
            $q->search = SearchText::forQuestion($q->prompt, $q->options, $q->answer);
        });
    }

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'meta' => 'array',
            'figure' => 'array',
            'option_figures' => 'array',
            'answer_figure' => 'array',
            'position' => 'integer',
            'points' => 'integer',
        ];
    }

    /**
     * Deterministic display order for shuffled elements (matching right column,
     * ordering items) — seeded by question id so the exam PDF, the online player
     * and the grader all see the SAME shuffle without storing it.
     *
     * @return array<int, int> canonical indexes in display order
     */
    public function shuffledIndexes(int $count): array
    {
        $indexes = range(0, max(0, $count - 1));
        mt_srand((int) $this->id * 7919 + 17);
        for ($i = count($indexes) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$indexes[$i], $indexes[$j]] = [$indexes[$j], $indexes[$i]];
        }
        mt_srand();

        return $indexes;
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(QuestionSet::class);
    }
}
