<?php

namespace App\Services;

use App\Models\ExemplarQuestion;
use App\Support\InlinePictures;
use Illuminate\Support\Facades\DB;

/**
 * Retrieves a few real Azerbaijani exam questions to attach to a generation as
 * STYLE exemplars — authentic phrasing/difficulty/format the model should mirror
 * (never copy). Subject is a soft filter; topic similarity does the ranking, so
 * a physics topic surfaces physics-flavoured exemplars, not English grammar.
 */
class ExemplarBank
{
    /** Map a form subject label to a canonical exemplar key (math, physics, …). */
    public function subjectKeyFor(?string $subject): ?string
    {
        if (! $subject) {
            return null;
        }

        return config('exemplars.subject_map')[mb_strtolower(trim($subject))] ?? null;
    }

    /**
     * Best-effort subject classification of a dataset row from its chapter/source
     * text (the source dataset has no subject column). First matching key wins;
     * null when nothing matches. Used at ingest time.
     */
    public function classify(string $text): ?string
    {
        // Azerbaijani dotted "İ" lowercases to "i" + U+0307 (combining dot above),
        // so a plain needle like "istilik" would never match the chapter "İstilik".
        // Drop the combining dot to normalise İ→i before substring matching.
        $t = str_replace("\u{0307}", '', mb_strtolower($text));

        foreach ((array) config('exemplars.classifier') as $key => $needles) {
            foreach ($needles as $needle) {
                if ($needle !== '' && mb_strpos($t, $needle) !== false) {
                    return $key;
                }
            }
        }

        return null;
    }

    /**
     * A handful of exemplars for a generation, ranked by topic similarity within
     * the requested subject. Returns [] when nothing relevant exists (better no
     * exemplar than a wrong-subject one).
     *
     * @param  array<int, string>  $types  requested question types (mcq, open, true_false, …)
     * @return array<int, array{type: string, prompt: string, options: array<int, string>, answer: string}>
     */
    public function examplesFor(?string $subjectKey, ?int $grade, ?string $query, array $types, int $limit): array
    {
        $limit = max(1, $limit);

        // The bank only holds mcq + open. Show mcq exemplars for mcq/true_false
        // requests, open exemplars for everything else; default to both.
        $bankTypes = [];
        if (in_array('mcq', $types, true) || in_array('true_false', $types, true)) {
            $bankTypes[] = 'mcq';
        }
        if (array_diff($types ?: ['open'], ['mcq', 'true_false']) !== []) {
            $bankTypes[] = 'open';
        }
        if ($bankTypes === []) {
            $bankTypes = ['mcq', 'open'];
        }

        $q = ExemplarQuestion::query()->whereIn('type', $bankTypes);

        if ($subjectKey !== null) {
            $q->where('subject_key', $subjectKey);
        }

        $query = trim((string) $query);
        $driver = DB::connection()->getDriverName();

        if ($query !== '' && $driver === 'pgsql') {
            $q->selectRaw("exemplar_questions.*, similarity(coalesce(topic, '') || ' ' || prompt, ?) AS sim", [$query])
                ->orderByDesc('sim');
            // With no subject filter we can't lean on the subject, so demand a
            // minimum topical overlap to avoid attaching unrelated questions.
            if ($subjectKey === null) {
                $q->whereRaw("similarity(coalesce(topic, '') || ' ' || prompt, ?) > 0.10", [$query]);
            }
        } elseif ($query !== '') {
            // SQLite (tests): term LIKE match on topic/prompt.
            $terms = array_values(array_filter(
                preg_split('/\s+/u', mb_strtolower($query)) ?: [],
                fn ($w) => mb_strlen($w) >= 4,
            ));
            if ($terms !== []) {
                $q->where(function ($w) use ($terms) {
                    foreach ($terms as $t) {
                        $w->orWhere('topic', 'LIKE', '%'.$t.'%')->orWhere('prompt', 'LIKE', '%'.$t.'%');
                    }
                });
            } elseif ($subjectKey === null) {
                return [];
            }
        } elseif ($subjectKey === null) {
            // No subject and no query → nothing to anchor on.
            return [];
        } else {
            // Subject known but no topic text → any exemplar of that subject works;
            // vary them across variants.
            $q->inRandomOrder();
        }

        $rows = $q->limit($limit * 3)->get();

        $cap = (int) config('exemplars.context_char_cap', 4000);
        $out = [];
        $used = 0;
        foreach ($rows as $r) {
            if (count($out) >= $limit) {
                break;
            }
            $options = is_array($r->options) ? array_values(array_filter(array_map('strval', $r->options), fn ($o) => $o !== '')) : [];
            $len = mb_strlen((string) $r->prompt) + mb_strlen(implode(' ', $options)) + mb_strlen((string) $r->answer);
            if ($used + $len > $cap && $out !== []) {
                break;
            }
            $out[] = [
                'type' => $r->type,
                'prompt' => InlinePictures::describe((string) $r->prompt),
                'options' => $options,
                'answer' => (string) ($r->answer ?? ''),
            ];
            $used += $len;
        }

        return $out;
    }
}
