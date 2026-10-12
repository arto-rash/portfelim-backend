<?php

namespace App\Services;

use App\Models\CurriculumBook;
use App\Models\CurriculumChapter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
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

    /**
     * The first part of the matching textbook edition (see booksFor()).
     */
    public function bookFor(string $curriculum, string $subjectKey, int $grade, ?string $language = null, ?string $sector = null): ?CurriculumBook
    {
        return $this->booksFor($curriculum, $subjectKey, $grade, $language, $sector)->first();
    }

    /**
     * The book shelves to look on, best first. In the Russian or English
     * sector Azərbaycan dili is the state-language course ('azlang_state')
     * and Rus dili, in the Russian sector, the native-language one
     * ('russian_native'), and Ədəbiyyat the sector's Литература course
     * ('rulit'); each falls back to the usual books.
     *
     * @return list<string>
     */
    public static function subjectKeysFor(string $subjectKey, ?string $sector): array
    {
        return match (true) {
            $subjectKey === 'azlang' && in_array($sector, ['ru', 'en'], true) => ['azlang_state', 'azlang'],
            $subjectKey === 'russian' && $sector === 'ru' => ['russian_native', 'russian'],
            $subjectKey === 'azlit' && $sector === 'ru' => ['rulit', 'azlit'],
            default => [$subjectKey],
        };
    }

    /**
     * Every part of the textbook edition for a (curriculum, subject, grade):
     * many books come in parts ("Riyaziyyat 6 (1-ci hissə)", "(2-ci hissə)",
     * "Биология - 7. (часть II)"), and the year's topics are spread across
     * them. Parts in order; of two copies of the same part, the newest.
     *
     * @return Collection<int, CurriculumBook>
     */
    public function booksFor(string $curriculum, string $subjectKey, int $grade, ?string $language = null, ?string $sector = null): Collection
    {
        // A literature test asked for in Russian, sector unsaid, is the
        // Russian sector's Литература.
        if ($sector === null && $subjectKey === 'azlit' && $this->normalizeLang($language) === 'ru') {
            $sector = 'ru';
        }

        foreach (self::subjectKeysFor($subjectKey, $sector) as $key) {
            // Newest edition first: trims.edu.az ("trims:N") over e-derslik,
            // then the later upload (higher id), then the later import.
            $books = CurriculumBook::query()
                ->where('curriculum', $curriculum)
                ->where('subject_key', $key)
                ->where('grade', $grade)
                ->get()
                ->sortBy(fn (CurriculumBook $b) => [
                    str_starts_with((string) $b->source_id, 'trims:') ? 0 : 1,
                    -(int) preg_replace('/\D/', '', (string) $b->source_id),
                    -($b->ingested_at?->getTimestamp() ?? 0),
                ])
                ->values();
            if ($books->isNotEmpty()) {
                break;
            }
        }

        if ($books->isEmpty()) {
            return $books;
        }

        // Multiple editions (e.g. Azerbaijani + Russian) for the same grade: use
        // the one whose language matches the requested test language. Falls back
        // to the Azerbaijani edition, then to the most recently ingested.
        $want = $this->normalizeLang($language);
        $edition = ($want !== null && $books->contains(fn ($b) => $this->bookLang($b) === $want))
            ? $want
            : ($books->contains(fn ($b) => $this->bookLang($b) === 'az') ? 'az' : $this->bookLang($books->first()));

        $books = $books->filter(fn ($b) => $this->bookLang($b) === $edition);
        // One source per edition: never trims part 1 with e-derslik part 2.
        $trims = $books->filter(fn ($b) => str_starts_with((string) $b->source_id, 'trims:'));
        if ($trims->isNotEmpty()) {
            $books = $trims;
        }

        return $books
            ->unique(fn ($b) => self::partOf((string) $b->title))
            ->sortBy(fn ($b) => self::partOf((string) $b->title))
            ->values();
    }

    /**
     * The part number a textbook title names: "1-ci hissə", "II hissə",
     * "hissə 2", "часть I", "2-я часть", "Part 2". 0 for a book in one piece.
     */
    public static function partOf(string $title): int
    {
        $t = strtr(mb_strtolower($title, 'UTF-8'), ['і' => 'i', 'х' => 'x']);
        $num = '(\d{1,2}|[ivx]{1,4})';
        $word = '(?:hiss|част|part)';
        if (preg_match('/(?<![\p{L}\d])'.$num.'\s*(?:-?\s*(?:ci|cı|cu|cü|ji|я|ая|ый|й)\b)?\.?\s*'.$word.'/u', $t, $m)
            || preg_match('/'.$word.'\p{L}*\.?\s*'.$num.'(?![\p{L}\d])/u', $t, $m)) {
            $n = $m[1];
            if (ctype_digit($n)) {
                return (int) $n;
            }
            $roman = ['i' => 1, 'v' => 5, 'x' => 10];
            $value = 0;
            for ($i = 0, $len = strlen($n); $i < $len; $i++) {
                $cur = $roman[$n[$i]];
                $next = $i + 1 < $len ? $roman[$n[$i + 1]] : 0;
                $value += $cur < $next ? -$cur : $cur;
            }

            return $value;
        }

        return 0;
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

        // "İnformatika" lowercases to "i̇nformatika" (i + combining dot).
        $label = str_replace("\u{0307}", '', mb_strtolower(trim($subject), 'UTF-8'));

        return config('curriculum.subject_map')[$label] ?? null;
    }

    /**
     * @return array{toc: array<int, string>, chapters: array<int, array{section: ?string, title: string, text: string}>}
     */
    public function contextFor(CurriculumBook|iterable $books, ?string $topic, ?string $instructions = null): array
    {
        $books = $books instanceof CurriculumBook ? collect([$books]) : collect($books)->values();
        $query = trim(($topic ?? '').' '.($instructions ?? ''));

        return ['toc' => $this->topicsOf($books), 'chapters' => $query === '' || $books->isEmpty() ? [] : $this->matchChapters($books, $query, (string) $topic)];
    }

    /**
     * The parts' topic lists one after another, each topic once.
     *
     * @param  Collection<int, CurriculumBook>  $books
     * @return array<int, string>
     */
    private function topicsOf(Collection $books): array
    {
        return array_values(array_unique(array_merge(...$books->map(fn ($b) => array_values($b->topics ?? []))->all() ?: [[]])));
    }

    /**
     * The chapters of all the parts, part by part, each in its own order.
     *
     * @param  Collection<int, CurriculumBook>  $books
     */
    private function chaptersOf(Collection $books): Builder
    {
        $ids = $books->pluck('id')->map(fn ($id) => (int) $id)->all();
        $order = 'CASE curriculum_book_id '.implode(' ', array_map(fn ($i) => "WHEN {$ids[$i]} THEN {$i}", array_keys($ids))).' END';

        return CurriculumChapter::query()
            ->whereIn('curriculum_book_id', $ids)
            ->orderByRaw($order)
            ->orderBy('position');
    }

    /** Words that name no topic of their own: "sahəsi" fits every shape, "məsələlər" every chapter. */
    private const GENERIC = ['mövzu', 'movzu', 'test', 'sual', 'dərs', 'ders', 'fəsil', 'fesil', 'tapşırıq', 'tapsiriq', 'məsələ', 'mesele',
        'hesabla', 'xassə', 'xasse', 'tətbiq', 'tetbiq', 'anlayış', 'anlayis', 'təkrar', 'tekrar', 'sinif', 'sahə', 'sahe', 'həcm', 'hecm',
        'uzunluq', 'qayda', 'tənlik', 'tenlik', 'ədəd', 'eded', 'nümunə', 'numune', 'həll', 'hell', 'üzrə', 'uzre', 'haqqında', 'haqqinda',
        'тема', 'урок', 'задач', 'площад', 'объем', 'объём', 'свойств', 'правил', 'решени', 'класс', 'повтор',
        'topic', 'lesson', 'problem', 'area', 'volume', 'propert', 'rule', 'review', 'grade', 'exercise'];

    /**
     * The stems of the topic's words that name it — folded, at most six
     * letters (Azerbaijani endings and ğ/q alternate: üçbucağın, üçbucaq),
     * generic words left out.
     *
     * @return list<string>
     */
    public static function topicStems(string $topic): array
    {
        $generic = array_map(self::fold(...), self::GENERIC);
        $all = [];
        $stems = [];
        foreach (preg_split('/\s+/u', self::fold($topic)) ?: [] as $word) {
            if (mb_strlen($word) < 4) {
                continue;
            }
            $stem = mb_substr($word, 0, 6);
            $all[] = $stem;
            foreach ($generic as $g) {
                if (str_starts_with($word, mb_substr($g, 0, 6)) || str_starts_with($g, $stem)) {
                    continue 2;
                }
            }
            $stems[] = $stem;
        }

        // A topic of generic words only ("Tənliklər") is named by them.
        return array_values(array_unique($stems ?: $all));
    }

    /** Whether a chapter's title shares a topic-naming word stem with the teacher's topic. */
    public static function titleMatches(string $title, array $stems): bool
    {
        foreach (preg_split('/\s+/u', self::fold($title)) ?: [] as $word) {
            foreach ($stems as $stem) {
                if (str_starts_with($word, $stem)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ə' => 'e', 'ı' => 'i', 'ö' => 'o', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'q', 'g' => 'q', "\u{0307}" => '', 'ё' => 'е']);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '');
    }

    /**
     * @return array{available: bool, subject: ?string, grade: int, topic_count: int, sample_topics: array<int, string>}
     */
    public function lookup(string $curriculum, ?string $subject, int $grade): array
    {
        $key = $this->subjectKeyFor($subject);
        $books = $key ? $this->booksFor($curriculum, $key, $grade) : collect();

        $topics = $this->topicsOf($books);
        // Prefer the numbered topics for the sample chip.
        $numbered = array_values(array_filter($topics, fn ($t) => (bool) preg_match('/^\d/u', $t)));

        return [
            'available' => $books->isNotEmpty(),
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
    private function matchChapters(Collection $books, string $query, string $topic = ''): array
    {
        // Excerpts only when they are really about the teacher's topic: a
        // grade-11 book has no triangle chapter, and "Üçbucaq" once pulled
        // "Fəzada Dekart koordinat sistemi", which the model then wrote about.
        $stems = self::topicStems($topic !== '' ? $topic : $query);
        if (DB::connection()->getDriverName() === 'pgsql' && $this->embedder?->enabled()) {
            try {
                $semantic = $this->matchChaptersSemantic($books, $query, $stems);
                if ($semantic !== []) {
                    return $semantic;
                }
            } catch (Throwable) {
                // Embedder down / chapters not yet embedded — fall back to lexical.
            }
        }

        return $this->matchChaptersLexical($books, $query, $stems);
    }

    /**
     * Rank chapters by cosine distance between their embedding and the query
     * embedding (pgvector `<=>`). Returns [] when no chapter is embedded yet.
     *
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function matchChaptersSemantic(Collection $books, string $query, array $stems = []): array
    {
        $vector = $this->embedder->embedOne($query, 'query');
        if ($vector === []) {
            return [];
        }

        $max = (int) config('curriculum.max_chapters', 3);
        $literal = Embedder::toVectorLiteral($vector);
        $chapters = CurriculumChapter::query()
            ->whereIn('curriculum_book_id', $books->pluck('id')->all())
            ->whereNotNull('embedding')
            ->select('curriculum_chapters.*')
            ->selectRaw('embedding <=> ? AS distance', [$literal])
            ->orderByRaw('embedding <=> ?', [$literal])
            ->limit($max)
            ->get();

        // The nearest chapter is always some chapter. Kept: a very close one,
        // or a fairly close one whose title names the topic (cosine distance).
        $close = (float) config('curriculum.semantic_close', 0.25);
        $loose = (float) config('curriculum.semantic_loose', 0.5);
        $kept = $chapters->filter(fn ($c) => (float) $c->distance <= $close
            || ((float) $c->distance <= $loose && self::titleMatches((string) $c->title, $stems)));

        return $this->capChapters($kept);
    }

    /**
     * @return array<int, array{section: ?string, title: string, text: string}>
     */
    private function matchChaptersLexical(Collection $books, string $query, array $stems = []): array
    {
        $max = (int) config('curriculum.max_chapters', 3);
        $terms = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower($query)) ?: [],
            fn ($w) => mb_strlen($w) >= 3,
        ));

        $q = $this->chaptersOf($books);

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

        $chapters = $q->limit($max * 10)->get();

        // A word in the text is not enough ("üçbucaq" turns up in many lessons):
        // the chapter's title must name the topic.
        return $this->capChapters($chapters->filter(fn ($c) => self::titleMatches((string) $c->title, $stems)));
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
