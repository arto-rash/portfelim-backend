<?php

namespace App\Services;

use App\Models\CurriculumBook;
use App\Models\CurriculumChapter;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Finds the official textbook for a (curriculum, subject, grade) and returns
 * the grounding context to feed the generator: the full topic list (always) +
 * the lesson text of the chapters that best match the teacher's topic. The
 * topic list makes the AI curriculum-aware even for scanned books whose lesson
 * text couldn't be extracted; the chapter text adds depth when available.
 *
 * Chapter matching prefers semantic similarity (LocRet-small embeddings via
 * pgvector) and falls back to trigram/LIKE when the embedder is unavailable.
 */
class CurriculumGrounding
{
    public function __construct(private ?Embedder $embedder = null) {}

    public function bookFor(string $curriculum, string $subjectKey, int $grade, ?string $language = null): ?CurriculumBook
    {
        $books = CurriculumBook::query()
            ->where('curriculum', $curriculum)
            ->where('subject_key', $subjectKey)
            ->where('grade', $grade)
            ->latest('ingested_at')
            ->get();

        if ($books->count() <= 1) {
            return $books->first();
        }

        // Multiple editions (e.g. Azerbaijani + Russian) for the same grade: use
        // the one whose language matches the requested test language. Falls back
        // to the Azerbaijani edition, then to the most recently ingested.
        $want = $this->normalizeLang($language);
        if ($want !== null) {
            $match = $books->first(fn ($b) => $this->bookLang($b) === $want);
            if ($match !== null) {
                return $match;
            }
        }

        return $books->first(fn ($b) => $this->bookLang($b) === 'az') ?? $books->first();
    }

    /** A book's language, inferred from its title (Cyrillic → Russian, else Azerbaijani). */
    private function bookLang(CurriculumBook $book): string
    {
        return preg_match('/\p{Cyrillic}/u', (string) $book->title) ? 'ru' : 'az';
    }

    /** Map a requested test language to an edition code ('az' | 'ru'), or null if it doesn't matter. */
    private function normalizeLang(?string $language): ?string
    {
        $l = mb_strtolower(trim((string) $language));
        if ($l === '' || $l === 'auto') {
            return null;
        }
        if (str_contains($l, 'rus') || str_contains($l, 'рус')) {
            return 'ru';
        }
        if (str_contains($l, 'azər') || str_contains($l, 'azer')) {
            return 'az';
        }

        return null;
    }

    /** Map a form / textbook subject label to a canonical key (math, physics, …). */
    public function subjectKeyFor(?string $subject): ?string
    {
        if (! $subject) {
            return null;
        }

        return config('curriculum.subject_map')[mb_strtolower(trim($subject))] ?? null;
    }

    /**
     * @return array{toc: array<int, string>, chapters: array<int, array{section: ?string, title: string, text: string}>}
     */
    public function contextFor(CurriculumBook $book, ?string $topic, ?string $instructions = null): array
    {
        $toc = $book->topics ?? [];
        $query = trim(($topic ?? '').' '.($instructions ?? ''));

        return ['toc' => $toc, 'chapters' => $query === '' ? [] : $this->matchChapters($book, $query)];
    }

    /**
     * @return array{available: bool, subject: ?string, grade: int, topic_count: int, sample_topics: array<int, string>}
     */
    public function lookup(string $curriculum, ?string $subject, int $grade): array
    {
        $key = $this->subjectKeyFor($subject);
        $book = $key ? $this->bookFor($curriculum, $key, $grade) : null;

        $topics = $book?->topics ?? [];
        // Prefer the numbered topics for the sample chip.
        $numbered = array_values(array_filter($topics, fn ($t) => (bool) preg_match('/^\d/u', $t)));

        return [
            'available' => $book !== null,
            'subject' => $key ? config('curriculum.subject_labels')[$key] ?? $key : null,
            'grade' => $grade,
            'topic_count' => count($topics),
            'sample_topics' => array_slice($numbered ?: $topics, 0, 8),
        ];
    }

    /**
     * Top chapters whose meaning/text match the query, capped to a bounded amount
     * of text. Tries semantic (pgvector) first, then trigram (Postgres), then
     * LIKE term matching (SQLite in tests).
     *
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function matchChapters(CurriculumBook $book, string $query): array
    {
        if (DB::connection()->getDriverName() === 'pgsql' && $this->embedder?->enabled()) {
            try {
                $semantic = $this->matchChaptersSemantic($book, $query);
                if ($semantic !== []) {
                    return $semantic;
                }
            } catch (Throwable) {
                // Embedder down / chapters not yet embedded — fall back to lexical.
            }
        }

        return $this->matchChaptersLexical($book, $query);
    }

    /**
     * Rank chapters by cosine distance between their embedding and the query
     * embedding (pgvector `<=>`). Returns [] when no chapter is embedded yet.
     *
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function matchChaptersSemantic(CurriculumBook $book, string $query): array
    {
        $vector = $this->embedder->embedOne($query, 'query');
        if ($vector === []) {
            return [];
        }

        $max = (int) config('curriculum.max_chapters', 3);
        $chapters = $book->chapters()
            ->whereNotNull('embedding')
            ->orderByRaw('embedding <=> ?', [Embedder::toVectorLiteral($vector)])
            ->limit($max)
            ->get();

        return $this->capChapters($chapters);
    }

    /**
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function matchChaptersLexical(CurriculumBook $book, string $query): array
    {
        $max = (int) config('curriculum.max_chapters', 3);
        $terms = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower($query)) ?: [],
            fn ($w) => mb_strlen($w) >= 3,
        ));

        $q = $book->chapters();

        if (DB::connection()->getDriverName() === 'pgsql') {
            $q->selectRaw('curriculum_chapters.*, similarity(title, ?) AS sim', [$query])
                ->where(function ($w) use ($query, $terms) {
                    $w->whereRaw('similarity(title, ?) > 0.12', [$query]);
                    foreach ($terms as $t) {
                        $w->orWhere('title', 'ILIKE', '%'.$t.'%');
                    }
                    foreach (array_slice($terms, 0, 4) as $t) {
                        $w->orWhere('text', 'ILIKE', '%'.$t.'%');
                    }
                })
                ->orderByDesc('sim');
        } else {
            $q->where(function ($w) use ($terms) {
                foreach ($terms ?: [''] as $t) {
                    $w->orWhere('title', 'LIKE', '%'.$t.'%')->orWhere('text', 'LIKE', '%'.$t.'%');
                }
            });
        }

        $chapters = $q->limit($max * 2)->get();

        return $this->capChapters($chapters);
    }

    /**
     * Assemble matched chapter rows into the bounded context payload — cap the
     * count to max_chapters and total text to context_char_cap.
     *
     * @param  iterable<int, CurriculumChapter>  $chapters
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function capChapters(iterable $chapters): array
    {
        $max = (int) config('curriculum.max_chapters', 3);
        $cap = (int) config('curriculum.context_char_cap', 12000);
        $out = [];
        $used = 0;
        foreach ($chapters as $c) {
            if (count($out) >= $max || $used >= $cap) {
                break;
            }
            $text = mb_substr((string) $c->text, 0, max(0, $cap - $used));
            $out[] = ['section' => $c->section, 'title' => $c->title, 'text' => $text];
            $used += mb_strlen($text);
        }

        return $out;
    }
}
