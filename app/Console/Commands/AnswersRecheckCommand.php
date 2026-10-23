<?php

namespace App\Console\Commands;

use App\Models\QuestionSet;
use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Today's answer check over tests made before it existed (or any chosen
 * ones), marking only: a question with more than one right option gets the
 * "several options are right" note, a key the check disagrees with gets the
 * "check this answer" note with the answer it found. Nothing a teacher wrote
 * or kept is changed — not a key, an option or an explanation — because an
 * old test may already be printed or live as a quiz; the teacher decides.
 * A question the teacher already confirmed, or one already rechecked, is
 * left alone.
 *
 * The check runs twice and only what both runs find is marked: one run's
 * stray doubt would otherwise land on a right key in a test the teacher has
 * long been using. An answer the check merely rewrote ("$25$" → "25") is no
 * doubt at all; only its own doubt (check_key) or a key the code ran to
 * another answer (key_fixed) counts.
 */
class AnswersRecheckCommand extends Command
{
    protected $signature = 'answers:recheck
        {--before= : only tests created before this date (e.g. 2026-10-13 20:00)}
        {--set=* : only these test ids}
        {--dry : report what would be marked, write nothing}
        {--limit=0 : stop after N tests}';

    protected $description = 'Re-run the answer check over older tests, marking doubtful questions only (never changing them)';

    public function handle(AnswerChecker $checker, OpenRouterService $ai): int
    {
        $sets = QuestionSet::query()->where('status', QuestionSet::STATUS_COMPLETED)->with('questions')->orderBy('id');
        if ($ids = $this->option('set')) {
            $sets->whereIn('id', array_map('intval', $ids));
        }
        if ($before = $this->option('before')) {
            $sets->where('created_at', '<', $before);
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $sets->limit($limit);
        }
        $dry = (bool) $this->option('dry');
        $total = ['sets' => 0, 'questions' => 0, 'several' => 0, 'key' => 0];

        foreach ($sets->get() as $set) {
            $todo = $set->questions->filter(fn ($q) => in_array($q->type, ['mcq', 'true_false', 'fill_blank', 'matching', 'ordering'], true)
                && empty($q->meta['rechecked']) && empty($q->meta['key_confirmed']))->values();
            if ($todo->isEmpty()) {
                continue;
            }
            $before = $todo->map(fn ($q) => [
                'type' => $q->type, 'prompt' => $q->prompt, 'passage' => $q->passage, 'options' => $q->options, 'answer' => $q->answer,
                'explanation' => $q->explanation, 'figure' => $q->figure, 'option_figures' => $q->option_figures, 'meta' => $q->meta ?? [],
            ])->all();
            try {
                $runs = [];
                foreach ([1, 2] as $_) {
                    $runs[] = $checker->check($before, (string) ($set->language ?: 'Azerbaijani'), $ai, $set->id);
                }
            } catch (Throwable $e) {
                $this->warn("set {$set->id}: check failed — {$e->getMessage()}");

                continue;
            }
            $marked = [];
            foreach ($todo as $i => $q) {
                [$a, $b] = [$runs[0][$i], $runs[1][$i]];
                $meta = $q->meta ?? [];
                $note = null;
                // A blank's key doubted in words alone is mostly the same answer said
                // otherwise ("$25$" / "25", "1-ci" / "I"): only a key the code disproves counts.
                $doubt = fn ($r) => ! empty($r['meta']['key_fixed']) || (! empty($r['meta']['check_key']) && $q->type !== 'fill_blank');
                if (count($a['meta']['ambiguous'] ?? []) > 1 && count($b['meta']['ambiguous'] ?? []) > 1) {
                    $meta['ambiguous'] = $a['meta']['ambiguous'];
                    $note = 'several '.implode(',', $a['meta']['ambiguous']);
                    $total['several']++;
                } elseif ($doubt($a) && $doubt($b)) {
                    // The check found another answer (or the code ran to another one): said, never put in its place.
                    $meta['check_key'] = true;
                    $suggestion = ! empty($a['meta']['key_suggestion']) ? $a['meta']['key_suggestion'] : (string) $a['answer'];
                    $meta['key_suggestion'] = mb_substr(strip_tags($suggestion), 0, 300);
                    $note = 'key → '.mb_substr($meta['key_suggestion'], 0, 50);
                    $total['key']++;
                }
                $meta['rechecked'] = now()->toDateString();
                if ($note !== null) {
                    $marked[] = "Q{$q->position}: {$note}";
                }
                if (! $dry) {
                    $q->forceFill(['meta' => $meta])->save();
                }
            }
            $total['sets']++;
            $total['questions'] += $todo->count();
            $this->line("set {$set->id} «".mb_substr($set->title, 0, 40).'» ('.$todo->count().' checked)'.($marked ? ': '.implode(' | ', $marked) : ': nothing doubtful'));
        }

        $this->info(($dry ? '[dry] ' : '')."{$total['sets']} tests, {$total['questions']} questions: {$total['several']} with several right options, {$total['key']} with a doubtful key.");

        return self::SUCCESS;
    }
}
