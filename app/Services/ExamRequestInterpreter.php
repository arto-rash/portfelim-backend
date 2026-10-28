<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\User;
use App\Support\FigureIntent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reads the one sentence a teacher types on the new-exam page ("9-cu sinif,
 * kvadratik funksiya, 15 sual, 3-ü açıq") into the form's fields, so the page
 * can show what it understood as chips and submit exactly what the full form
 * would.
 *
 * One small structured call to a fast model; everything it says is checked
 * against the allowed values here. The teacher's earlier tests are matched
 * locally (never sent to the model), so the cached reading of a sentence is
 * the same for everyone and only the matching is per teacher.
 *
 * Nothing here can block the page: with no key, a timeout or a bad answer
 * the result says understood=false and the page keeps its defaults.
 */
final class ExamRequestInterpreter
{
    /** The frontend's SUBJECT_KEYS (frontend/app/(app)/new/page.tsx), with how teachers say them. */
    public const SUBJECTS = [
        'subj_math' => 'Mathematics – "riyaziyyat", "cəbr", "həndəsə", "математика", "алгебра", "геометрия", "math"',
        'subj_azlang' => 'Azerbaijani language – "Azərbaycan dili", "ana dili", "азербайджанский язык"',
        'subj_azlit' => 'Literature – "ədəbiyyat", "литература", "literature"',
        'subj_english' => 'English language – "ingilis dili", "английский", "English"',
        'subj_russian' => 'Russian language – "rus dili", "русский язык", "Russian"',
        'subj_physics' => 'Physics – "fizika", "физика"',
        'subj_chemistry' => 'Chemistry – "kimya", "химия"',
        'subj_biology' => 'Biology – "biologiya", "биология"',
        'subj_history' => 'History – "tarix", "Azərbaycan tarixi", "ümumi tarix", "история"',
        'subj_geography' => 'Geography – "coğrafiya", "география"',
        'subj_informatics' => 'Informatics / computer science / programming – "informatika", "информатика"',
        'subj_science' => 'Primary-school science – "həyat bilgisi", "təbiət", "окружающий мир"',
        'subj_music' => 'Music – "musiqi", "solfecio", "musiqi nəzəriyyəsi", "музыка", "сольфеджио", "music"',
        // Astronomy is switched off until it is ready (2026-10-22): 'subj_astronomy' => 'Astronomy – "astronomiya", "астрономия", "astronomy"',
    ];

    /** The values the frontend's language list sends (lib/examLanguages.ts). */
    public const LANGUAGES = ['Azerbaijani', 'Russian', 'English', 'Turkish', 'Arabic', 'French', 'German', 'Spanish'];

    /** The most variants one request may ask for (the form's variant picker). */
    public const MAX_VARIANTS = 10;

    /** The school sectors (language of instruction): Azerbaijani, Russian, English. */
    public const SECTORS = ['az', 'ru', 'en'];

    /** The language a sector's lessons are taught in. */
    private const SECTOR_LANGUAGE = ['az' => 'Azerbaijani', 'ru' => 'Russian', 'en' => 'English'];

    public const GRADES = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', 'university'];

    /** The clarifying question when the model gives none (or a bad one). */
    private const ASK_TOPIC = [
        'az' => 'Hansı mövzu? — məs. Kəsrlər',
        'ru' => 'Какая тема? — например, Дроби',
        'en' => 'Which topic? — e.g. Fractions',
    ];

    /** The topic example in that question, fitting the subject (the default is maths). */
    private const TOPIC_EXAMPLE = [
        'subj_physics' => ['az' => 'Nyuton qanunları', 'ru' => 'Законы Ньютона', 'en' => "Newton's laws"],
        'subj_chemistry' => ['az' => 'Dövri sistem', 'ru' => 'Периодическая система', 'en' => 'The periodic table'],
        'subj_biology' => ['az' => 'Hüceyrə', 'ru' => 'Клетка', 'en' => 'The cell'],
        'subj_informatics' => ['az' => 'Alqoritmlər', 'ru' => 'Алгоритмы', 'en' => 'Algorithms'],
        'subj_azlang' => ['az' => 'İsim', 'ru' => 'Существительное', 'en' => 'Nouns'],
        'subj_azlit' => ['az' => 'Nağıllar', 'ru' => 'Сказки', 'en' => 'Fairy tales'],
        'subj_history' => ['az' => 'Səfəvilər dövləti', 'ru' => 'Государство Сефевидов', 'en' => 'The Safavid state'],
        'subj_geography' => ['az' => 'Materiklər', 'ru' => 'Материки', 'en' => 'Continents'],
        'subj_english' => ['az' => 'Present Simple', 'ru' => 'Present Simple', 'en' => 'Present Simple'],
        'subj_russian' => ['az' => 'Существительное', 'ru' => 'Существительное', 'en' => 'Nouns'],
        'subj_science' => ['az' => 'Bitkilər', 'ru' => 'Растения', 'en' => 'Plants'],
        'subj_music' => ['az' => 'İntervallar', 'ru' => 'Интервалы', 'en' => 'Intervals'],
        'subj_astronomy' => ['az' => 'Ayın fazaları', 'ru' => 'Фазы Луны', 'en' => 'The Moon\'s phases'],
    ];

    private const UI_LANGUAGE = ['az' => 'Azerbaijani', 'ru' => 'Russian', 'en' => 'English'];

    /** The teacher's request for figures, put into the instructions when the model left it out. */
    private const ASKED_PHRASE = [
        'picture' => ['' => 'şəkillər olsun', 'Russian' => 'с картинками', 'English' => 'with pictures'],
        'map' => ['' => 'xəritə ilə', 'Russian' => 'с картой', 'English' => 'with a map'],
        'figures' => ['' => 'fiqurlarla', 'Russian' => 'с чертежами', 'English' => 'with figures'],
        'graphs' => ['' => 'qrafiklərlə', 'Russian' => 'с графиками', 'English' => 'with graphs'],
    ];

    /** Words that name a standardized exam; without one, "exam" is dropped. */
    private const EXAM_NAMES = '/buraxıl|buraxil|выпускн|q[əe]bul|при[её]мн|вступит|\\bmiq\\b|olimpiad|олимпиад|\\b(sat|ielts|toefl|gre|dim)\\b/iu';

    private const RULES = <<<'TXT'
    A teacher describes, in one free sentence, a test they want generated. Read it into fields. Fill a field ONLY from what the sentence says (or, for "subject", what its topic plainly belongs to); otherwise leave it empty ("" or 0). Never invent.

    Fields:
    - subject: the school subject key, from:
    {subjects}
      A topic that plainly belongs to one subject sets it even if unnamed ("kvadratik funksiya" → subj_math, "fotosintez" → subj_biology). Fill it whenever a subject is named, also together with an exam.
    - course: when the test is about a specific technology, programming language, tool or a non-school / professional course (Python, Excel, SQL, Photoshop, marketinq, mühasibat, sürücülük qaydaları, İT kursu…) and NO school grade is said, its name as the teacher writes it, capitalised ("Python"); then subject is "". An age ("15 yaşlı", "для детей 12 лет") is not a grade: it goes into instructions ("15 yaşlı uşaqlar üçün"). With a grade ("9-cu sinif, python") it is a school subject instead and course is "".
    - exam: a standardized exam slug ONLY when the sentence names that exam (Buraxılış, Qəbul, MİQ, olimpiada, SAT, IELTS, TOEFL, GRE), from:
    {exams}
      "Buraxılış" alone (no grade) is buraxilis-11; "9-cu sinif buraxılış" is buraxilis-9. "Qəbul" with a group number is qebul-N. "MİQ"/"müəllimlərin işə qəbulu" is miq. "olimpiada" is olimpiada.
      The words imtahan, test, sınaq, yoxlama, quiz, exam, экзамен, контрольная on their own mean an ordinary school test: exam "". A grade ("9-lar", "9-cu sinif", "11 класс") on its own is a grade, never a Buraxılış exam.
    - exam_subject: with an exam, the subject key it is for ("Buraxılış, ingilis dili" → subj_english); else "".
    - grade: "1"–"11" ("9-cu sinif", "9 класс", "grade 9"), "university" for university students; "" with an exam or when unsaid.
    - topic: what the questions are about, as a short title (2–6 words, at most 60 characters) in the sentence's language, first letter capital ("Kvadratik funksiya"). When the teacher lists what the test covers, keep the list as they wrote it, never summed up into a general word ("Binomial, Puasson və normal paylanma" stays so, not "Paylanmalar"; up to 100 characters). Not the subject name alone, not the grade, count or exam. "" when no topic is given, and "" when the teacher only asks for a test like an earlier one of theirs.
    - variants: how many variants (versions) of the test are wanted, when the sentence says so ("2 variant", "2 варианта", "two versions", "A və B variantı" → 2); 0 when unsaid. At most 10. Answer options are not variants: "4 variantlı suallar", "hər sualda 5 variant", "4 варианта ответа" leave variants 0 (that is the instructions' business).
    - total: the number of questions in EACH variant if stated, else 0. A count next to variants is per variant: "2 variant, 20 sual", "2 variant, hərəsində 20 sual", "2 варианта по 20 вопросов", "2 versions, 20 questions" all give total 20 – never divide or multiply by the variants. Only an explicit word for "in all" divides: "2 variant, cəmi 20 sual" / "ümumi 20 sual" / "всего 20 вопросов" / "20 questions in total" give total 10.
    - counts: questions per type ONLY as stated; every unstated type 0. The number goes on the type written right after it: "15 sual, 3-ü açıq" → total 15, open 3, the rest 0; "8 sual, 2 boşluq doldurma" → total 8, fill_blank 2, the rest 0. A list of sub-topics in brackets is never a count. Types:
    {types}
    - only: the types the teacher allows exclusively ("hamısı test olsun" → ["mcq"], "yalnız açıq suallar" → ["open"]); [] otherwise.
    - difficulty: "easy" (asan, sadə, лёгкий), "medium" (orta), "hard" (çətin, сложный), "olympiad" (olimpiada səviyyəsi); "" when unsaid.
    - assessment_type: "diagnostic" (diaqnostik, ilkin yoxlama), "formative" (formativ, gündəlik yoxlama), "summative" (summativ, KSQ, BSQ, yekun), "exam_prep" (imtahana/buraxılışa hazırlıq, sınaq), "homework" (ev tapşırığı, домашнее задание), "competition" (yarış, müsabiqə); "" when unsaid.
    - language: the language the TEST must be written in, only when the sentence asks for it ("ingilis dilində", "на русском", "in English"): one of {languages}; else "". A subject such as "ingilis dili" is not a language request.
    - sector: the school sector (language of instruction) the students are in, only when the sentence says so: "ru" for the Russian sector ("rus bölməsi", "rus sektoru", "rus sektorunda", "русский сектор", "для русского сектора", "рус. сектор", "русская секция"), "en" for the English sector ("ingilis bölməsi", "ingilis sektoru", "English sector", "английский сектор"), "az" for the Azerbaijani sector ("Azərbaycan bölməsi", "az sektor", "азербайджанский сектор"); "" when unsaid. The sector is not a language request: it does not fill "language", and it is left out of instructions.
    - written_in: the language the sentence itself is written in, one of {languages}; "" if unclear.
    - reference: when the teacher wants it like one of their earlier tests ("Kəsrlər testim kimi", "keçən dəfəki Kəsrlər testinə bənzər", "like my Fractions test"), the words that name that test ("Kəsrlər"); else "".
    - instructions: anything else the question writer should know, in the teacher's own words and language ("qrafikli suallar da olsun"), WITHOUT repeating what the fields above already hold (subject, exam, grade, topic, numbers and types of questions, difficulty, purpose, language, the earlier test). "" when nothing remains.
    - question: only when there is nothing to write about – no topic, no exam and no earlier test – one short question in {ui} asking for the topic, with one example that fits the subject and grade, in the form "Hansı mövzu? — məs. Kəsrlər". Otherwise "".

    Examples:
    - "9-cu sinif, kvadratik funksiya, 15 sual, 3-ü açıq, qrafikli suallar da olsun" → subject subj_math, grade "9", topic "Kvadratik funksiya", total 15, counts open 3, instructions "qrafikli suallar da olsun".
    - "Buraxılış imtahanı, ingilis dili, 30 sual" → exam buraxilis-11, exam_subject subj_english, total 30, topic "".
    - "Kəsrlər testim kimi, amma 7-ci sinif üçün" → grade "7", reference "Kəsrlər", topic "".
    - "создай тест по интегралам, 11-ый класс. 2 варианта по 5 вопросов, только открытые, очень сложные" → subject subj_math, grade "11", topic "Интегралы", variants 2, total 5, counts open 5, only ["open"], difficulty "hard".
    - "тест по азербайджанскому языку, 5 класс, русский сектор" → subject subj_azlang, grade "5", sector "ru", language "".
    - "rus bölməsi üçün fizika 8-ci sinif, Nyuton qanunları" → subject subj_physics, grade "8", topic "Nyuton qanunları", sector "ru".
    - "testi hazırla" → everything empty, question "Hansı mövzu? — məs. Kəsrlər".
    TXT;

    public function __construct(private readonly OpenRouterService $ai) {}

    /**
     * @return array<string, mixed> the fields the page shows as chips (see the controller)
     */
    public function interpret(User $user, string $text, string $locale, string $purpose = 'exam'): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $locale = array_key_exists($locale, self::UI_LANGUAGE) ? $locale : 'az';
        $max = (int) config('credits.max_questions_per_set', 50);
        $defaultTotal = $purpose === 'homework' ? 8 : 12;

        $read = $this->read($text, $locale, $max);
        $tests = $this->tests($user);
        $refs = $this->matchReference($read['reference'] ?? '', $text, $tests);
        if ($read !== null) {
            $mix = $this->mix((int) $read['total'], $read['counts'], $read['only'], $max, $defaultTotal);
            $variants = $read['variants'] ?? 0;
        } else {
            // The model did not answer: the numbers the sentence says plainly
            // ("20 sual, 10-u açıq") still count, so the test is not made at
            // the default size.
            [$total, $counts, $variants] = self::numbersAlone($text, $max);
            $mix = $total > 0 || array_sum($counts) > 0
                ? $this->mix($total, $counts, [], $max, $defaultTotal)
                : ['total' => null, 'counts' => null];
        }

        $result = [
            'understood' => $read !== null,
            'subject' => $read['subject'] ?? null,
            'course' => $read['course'] ?? null,
            'exam' => $read['exam'] ?? null,
            'exam_subject' => $read['exam_subject'] ?? null,
            'grade' => $read['grade'] ?? null,
            // A course with no narrower topic is the topic itself ("Python").
            'topic' => $read['topic'] ?? $read['course'] ?? null,
            // Questions per variant; null when the sentence names no variants.
            'variants' => $variants > 1 ? $variants : null,
            'total' => $mix['total'],
            'counts' => $mix['counts'],
            'difficulty' => $read['difficulty'] ?? null,
            'assessment_type' => $read['assessment_type'] ?? null,
            'purpose' => ($read['assessment_type'] ?? null) === 'homework' ? QuestionSet::PURPOSE_HOMEWORK : null,
            'language' => $read ? ($read['language'] ?? self::defaultLanguage($read['subject'] ?? $read['exam_subject'] ?? null, $read['sector'] ?? null)) : null,
            'sector' => $read['sector'] ?? null,
            // Not a request: what the page falls back to when nothing says
            // which language the test is in and there is no material to read.
            'sentence_language' => $read['written_in'] ?? null,
            'reference_set_ids' => $refs->pluck('id')->all(),
            'references' => $refs->map(fn ($t) => ['id' => $t->id, 'title' => $t->title])->values()->all(),
            'instructions' => $read['instructions'] ?? null,
            'needs' => null,
            // The hint card's figure item: which kind fits what the sentence
            // is about, and whether the sentence already asks for it.
            'figure_hint' => null,
            'figures_asked' => false,
        ];

        if ($read !== null) {
            $asked = FigureIntent::asked($text, $result['topic']);
            $result['figure_hint'] = FigureIntent::hint($result['subject'] ?? $result['exam_subject'], $result['topic'], $result['course'], $result['grade'])
                ?? $asked;
            $result['figures_asked'] = $asked !== null;
            // Asked for, the request reaches the writer even when the model
            // left it out of the instructions: the generator reads figures
            // from them (OpenRouterService::mentionsFigures).
            if ($asked !== null && ! OpenRouterService::mentionsFigures((string) $result['instructions'])) {
                $phrase = self::ASKED_PHRASE[$asked][$read['written_in'] ?? ''] ?? self::ASKED_PHRASE[$asked][''];
                $before = rtrim((string) $result['instructions'], ' .,;');
                $result['instructions'] = $before === '' ? $phrase : "{$before}, {$phrase}";
            }
        }

        // Something to write about: a topic, an exam (its format is the
        // content) or an earlier test. Files the page holds are its business.
        if ($read !== null && ! $result['topic'] && ! $result['exam'] && $refs->isEmpty()) {
            $result['needs'] = self::askTopic($read['question'] ?? null, $result['subject'] ?? $result['exam_subject'], $locale);
        }

        return $result;
    }

    /**
     * The model's question when it fits the subject, else ours with an
     * example from the subject: the prompt's own example ("Kəsrlər") must
     * not reach an Azərbaycan dili teacher.
     */
    public static function askTopic(?string $question, ?string $subject, string $locale): string
    {
        $example = self::TOPIC_EXAMPLE[$subject ?? ''][$locale] ?? null;
        $fractions = $question !== null && preg_match('/kəsr|дроб|fraction/iu', $question);
        if ($question && ! ($example !== null && $fractions)) {
            return $question;
        }
        if ($example === null) {
            return self::ASK_TOPIC[$locale];
        }

        return preg_replace('/(— (?:məs\.|например,|e\.g\.) ).*$/u', '${1}'.$example, self::ASK_TOPIC[$locale]);
    }

    /**
     * The test's language when the sentence asks for none: Azərbaycan dili is
     * written in Azerbaijani (in the Russian sector too, where Azerbaijani is
     * the state language); another subject in a named sector is taught, and
     * tested, in the sector's language. Literature is not pinned: Russian and
     * English literature classes exist. Null leaves it to the page (material,
     * the sentence's language).
     */
    public static function defaultLanguage(?string $subject, ?string $sector): ?string
    {
        if ($subject === 'subj_azlang') {
            return 'Azerbaijani';
        }
        if (in_array($subject, ['subj_english', 'subj_russian', 'subj_azlit'], true)) {
            return null;
        }

        return self::SECTOR_LANGUAGE[$sector ?? ''] ?? null;
    }

    /**
     * The model's reading of the sentence, validated, or null. Cached briefly
     * by sentence: a teacher pausing twice on the same words pays once.
     *
     * @return array<string, mixed>|null
     */
    private function read(string $text, string $locale, int $max): ?array
    {
        if ($text === '' || empty(config('services.openrouter.key'))) {
            return null;
        }

        $key = 'exam-interpret:v10:'.sha1($locale."\n".$text);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $started = microtime(true);
        $answer = $this->ai->structured(
            (string) (config('services.openrouter.interpret_model') ?: config('services.openrouter.model')),
            $this->system($locale),
            json_encode(['sentence' => $text], JSON_UNESCAPED_UNICODE),
            'exam_request',
            $this->schema(),
            maxTokens: 500,
            timeout: 8,
        );

        if ($answer === null) {
            // At error level: production keeps only errors, and a silent
            // failure here once made a 20-question test with 12.
            Log::error('exam interpret: no answer, numbers read from the sentence alone', [
                'seconds' => round(microtime(true) - $started, 1),
                'length' => mb_strlen($text),
            ]);

            return null;
        }

        $read = $this->validated($answer['data'], $locale, $max, $text);
        if ($read === null) {
            Log::error('exam interpret: rejected answer', ['answer' => $answer['data']]);

            return null;
        }

        Cache::put($key, $read, now()->addMinutes(10));

        return $read;
    }

    private function system(string $locale): string
    {
        $subjects = collect(self::SUBJECTS)->map(fn ($say, $key) => "    - {$key}: {$say}")->implode("\n");
        $exams = collect(config('exams'))->map(fn ($e, $slug) => "    - {$slug}: {$e['name']}")->implode("\n");

        return strtr(self::RULES, [
            '{subjects}' => $subjects,
            '{exams}' => $exams,
            '{types}' => QuestionMixResolver::TYPE_GUIDE,
            '{languages}' => implode(', ', self::LANGUAGES),
            '{ui}' => self::UI_LANGUAGE[$locale],
        ]);
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        $str = ['type' => 'string'];
        $enum = fn (array $values) => ['type' => 'string', 'enum' => array_values(array_merge([''], $values))];
        $types = Question::TYPES;

        $properties = [
            'subject' => $enum(array_keys(self::SUBJECTS)),
            'exam' => $enum(array_keys(config('exams'))),
            'exam_subject' => $enum(array_keys(self::SUBJECTS)),
            'grade' => $enum(self::GRADES),
            'course' => $str,
            'topic' => $str,
            'variants' => ['type' => 'integer'],
            'total' => ['type' => 'integer'],
            'counts' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => array_fill_keys($types, ['type' => 'integer']),
                'required' => $types,
            ],
            'only' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $types]],
            'difficulty' => $enum(QuestionSet::DIFFICULTIES),
            'assessment_type' => $enum(QuestionSet::ASSESSMENT_TYPES),
            'language' => $enum(self::LANGUAGES),
            'written_in' => $enum(self::LANGUAGES),
            'sector' => $enum(self::SECTORS),
            'reference' => $str,
            'instructions' => $str,
            'question' => $str,
        ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
            'required' => array_keys($properties),
        ];
    }

    /**
     * Only allowed values survive; a field out of bounds becomes empty rather
     * than sinking the whole reading. Null only when the answer is not the
     * object asked for.
     *
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>|null
     */
    private function validated(array $a, string $locale, int $max, string $sentence = ''): ?array
    {
        if (! array_key_exists('topic', $a) || ! array_key_exists('counts', $a)) {
            return null;
        }

        $pick = fn (string $field, array $allowed) => is_string($a[$field] ?? null) && in_array($a[$field], $allowed, true) ? $a[$field] : null;
        $text = function (string $field, int $limit) use ($a): ?string {
            $v = is_string($a[$field] ?? null) ? trim(preg_replace('/\s+/u', ' ', $a[$field]) ?? '') : '';

            return $v === '' ? null : mb_substr($v, 0, $limit);
        };

        $exam = $pick('exam', array_keys(config('exams')));
        // A standardized exam only when the sentence names one: "imtahan
        // yarat 9-lar üçün" is an ordinary 9th-grade test, not Buraxılış.
        $grade = $pick('grade', self::GRADES);
        if ($exam !== null && ! preg_match(self::EXAM_NAMES, $sentence)) {
            $exam = null;
            // The model may have left the grade empty for the exam it imagined.
            if ($grade === null && preg_match('/\b(1[01]|[1-9])\s*-?\s*(?:c[uüiı]|[ıi]nc[ıi]|lar|lər|ый|ой|ий|й)?\s*(?:sinif|класс|кл\b|grade)|\b(1[01]|[1-9])\s*-\s*(?:lar|lər)\b|grade\s*(1[01]|[1-9])\b/iu', $sentence, $m)) {
                $grade = ($m[1] ?? '') ?: (($m[2] ?? '') ?: ($m[3] ?? null));
            }
        }
        $subject = $pick('subject', array_keys(self::SUBJECTS));
        // A course (Python, Excel…) is not a school subject: no curriculum.
        $course = $grade === null ? $text('course', 60) : null;
        if ($course !== null && mb_strlen($course) > 4 && mb_strtoupper($course) === $course) {
            $course = mb_convert_case(mb_strtolower($course), MB_CASE_TITLE); // "MARKETINQ" → "Marketinq"
        }
        $examSubject = $pick('exam_subject', array_keys(self::SUBJECTS));
        $counts = [];
        foreach (Question::TYPES as $type) {
            $n = $a['counts'][$type] ?? 0;
            $counts[$type] = is_int($n) && $n > 0 && $n <= $max ? $n : 0;
        }
        $only = array_values(array_unique(array_filter(
            is_array($a['only'] ?? null) ? $a['only'] : [],
            fn ($t) => in_array($t, Question::TYPES, true),
        )));
        $total = is_int($a['total'] ?? null) && $a['total'] > 0 ? min($a['total'], $max) : 0;
        $variants = is_int($a['variants'] ?? null) && $a['variants'] > 1 ? min($a['variants'], self::MAX_VARIANTS) : 0;
        // The teacher's own numbers win over the model's reading of them.
        [$total, $counts, $only] = self::statedNumbers($sentence, $variants, $total, $counts, $only, $max);

        $question = $text('question', 140);
        // A question in the wrong script or without the "?" is not one to show.
        if ($question !== null && ! str_contains($question, '?')) {
            $question = null;
        }

        return [
            'subject' => $exam || $course ? null : ($subject ?? $examSubject),
            'course' => $exam ? null : $course,
            'exam' => $exam,
            'exam_subject' => $exam ? ($examSubject ?? $subject) : null,
            'grade' => $exam ? null : $grade,
            'topic' => $text('topic', 120),
            'variants' => $variants,
            'total' => $total,
            'counts' => $counts,
            'only' => $only,
            'difficulty' => $pick('difficulty', QuestionSet::DIFFICULTIES),
            'assessment_type' => $pick('assessment_type', QuestionSet::ASSESSMENT_TYPES),
            'language' => $pick('language', self::LANGUAGES),
            'written_in' => $pick('written_in', self::LANGUAGES),
            'sector' => $pick('sector', self::SECTORS),
            'reference' => $text('reference', 120) ?? '',
            'instructions' => $text('instructions', 2000),
            'question' => $question,
        ];
    }

    /** A count written right before a type ("2 boşluq doldurma", "3-ü açıq"), by its folded words. */
    private const TYPE_WORDS = [
        'fill_blank' => 'bosluq(?:\s+doldur\w*)?|bosluqlu|bos\s+xana\w*|buraxilmis\s+soz\w*|заполн\w*\s+пропуск\w*|пропуск\w*|fill\s+in(?:\s+the)?\s+blanks?|blanks?',
        'open' => 'aciq(?:\s+tipli)?|etrafli(?:\s+cavabli)?|открыт\w*|развернут\w*|развёрнут\w*|open(?:\s+ended)?|extended',
        'true_false' => 'dogru\s+(?:yanlis|sehv)|верно\s+неверно|true\s+false',
        'matching' => 'uygunlasdirma\w*|uygunluq\w*|на\s+соответствие|соответстви\w*|matching',
        'ordering' => 'siralama\w*|ardicilliq\w*|последовательн\w*|упорядоч\w*|ordering|sequenc\w*',
        'mcq' => 'test(?:\s+sual\w*)?|qapali|coxsecimli|тестов\w*|закрыт\w*|multiple\s+choice|mcq|closed',
    ];

    /**
     * Numbers read from the teacher's own sentence, checked against the
     * model's: the model has read "2 variant, 20 sual" as 10 per variant and
     * put the 2 of "2 boşluq doldurma" on test questions.
     *
     * - "N variant, M sual" is M in each variant, unless a word says "in all"
     *   (cəmi, ümumi, всего, in total…).
     * - "M <type>" is M of that type. A count the model gave another type is
     *   kept only when its number stands in the sentence unclaimed; "only"
     *   needs a word for it (yalnız, hamısı, только, only…).
     *
     * @param  array<string, int>  $counts
     * @param  list<string>  $only
     * @return array{0: int, 1: array<string, int>, 2: list<string>}
     */
    public static function statedNumbers(string $sentence, int $variants, int $total, array $counts, array $only, int $max): array
    {
        $t = ' '.self::fold($sentence).' ';
        if ($t === '  ') {
            return [$total, $counts, $only];
        }

        $inAll = preg_match('/\b(?:cemi|umumi|hamisi\s+birlikde|всего|в\s+сумме|итого|in\s+total|altogether|overall)\b/u', $t) === 1;
        $variantsSaid = preg_match('/\b([2-9]|10)\s*(?:variant|вариант|version)(?!li\b)/u', $t) === 1;
        if (($variants > 1 || $variantsSaid) && preg_match('/\b(\d{1,3})\s+(?:sual|вопрос\w*|question\w*|tapsiriq\w*|задани\w*)\b/u', $t, $m)) {
            // "cəmi 20 sual" over 2 variants is 10 in each.
            $per = $inAll && $variants > 1 ? intdiv((int) $m[1], $variants) : (int) $m[1];
            if ($per > 0 && $per <= $max) {
                $total = $per;
            }
        }

        $stated = [];
        $claimed = [];
        foreach (self::TYPE_WORDS as $type => $words) {
            if (preg_match_all('/\b(\d{1,2})\s+(?:(?:u|i|si|su|ni|nu|den|dan)\s+)?(?:'.$words.')\b/u', $t, $all, PREG_SET_ORDER)) {
                foreach ($all as $hit) {
                    $n = (int) $hit[1];
                    if ($n > 0 && $n <= $max && ! isset($stated[$type])) {
                        $stated[$type] = $n;
                        $claimed[] = $n;
                    }
                }
            }
        }
        if ($stated !== []) {
            preg_match_all('/\b(\d{1,2})\b/u', $t, $nums);
            $free = array_count_values(array_map('intval', $nums[1]));
            foreach ($claimed as $n) {
                $free[$n] = ($free[$n] ?? 1) - 1;
            }
            foreach ($counts as $type => $n) {
                if (isset($stated[$type])) {
                    $counts[$type] = $stated[$type];
                } elseif ($n > 0 && ($free[$n] ?? 0) > 0 && $n !== $total) {
                    $free[$n]--;
                } else {
                    $counts[$type] = 0;
                }
            }
        }
        if ($only !== [] && ! preg_match('/\b(?:yalniz|ancaq|hamisi|только|все|only|all)\b/u', $t)) {
            $only = [];
        }

        return [$total, $counts, $only];
    }

    /**
     * The numbers of a sentence the model did not read: the total ("20
     * sual"), the counts per type ("10-u açıq") and the variants ("2
     * variant"), by the same rules as statedNumbers. Zeros where unsaid.
     *
     * @return array{0: int, 1: array<string, int>, 2: int}
     */
    public static function numbersAlone(string $sentence, int $max): array
    {
        $t = ' '.self::fold($sentence).' ';
        $variants = preg_match('/\b([2-9]|10)\s*(?:variant|вариант|version)(?!li\b)/u', $t, $v) ? (int) $v[1] : 0;
        $total = 0;
        if (preg_match('/\b(\d{1,3})\s+(?:sual|вопрос\w*|question\w*|tapsiriq\w*|задани\w*)\b/u', $t, $m) && (int) $m[1] <= $max) {
            $total = (int) $m[1];
        }
        [$total, $counts] = self::statedNumbers($sentence, $variants, $total, array_fill_keys(Question::TYPES, 0), [], $max);

        return [$total, $counts, $variants];
    }

    /**
     * The total and the per-type mix to show. Stated numbers are kept; the
     * rest of a stated total goes to the types the teacher left open — test
     * questions first ("15 sual, 3-ü açıq" is 12 test + 3 açıq). Nothing
     * stated about types leaves the mix to the page's automatic balance.
     *
     * @param  array<string, int>  $stated  type => count, zeros for unstated
     * @param  list<string>  $only
     * @return array{total: ?int, counts: ?array<string, int>}
     */
    public function mix(int $total, array $stated, array $only, int $max, int $defaultTotal): array
    {
        $stated = array_filter($stated, fn ($n) => $n > 0);
        $sum = array_sum($stated);

        if ($sum === 0 && $only === []) {
            return ['total' => $total > 0 ? $total : null, 'counts' => null];
        }

        if ($sum > $max) {
            return ['total' => $max, 'counts' => null];
        }

        $total = max($total > 0 ? $total : ($sum ?: $defaultTotal), $sum);
        $total = min($total, $max);
        $remainder = $total - $sum;
        $counts = $stated;

        if ($remainder > 0) {
            if ($only !== []) {
                // "Only these types": the unstated ones among them share the rest.
                $takers = array_values(array_diff($only, array_keys($stated))) ?: array_keys($stated);
            } else {
                // Test questions take the rest, else open ones, else the stated types.
                $free = array_values(array_diff(['mcq', 'open'], array_keys($stated)));
                $takers = $free !== [] ? [$free[0]] : array_keys($stated);
            }
            $counts = $this->spread($counts, $takers, $remainder);
        }

        $ordered = [];
        foreach (Question::TYPES as $type) {
            if (($counts[$type] ?? 0) > 0) {
                $ordered[$type] = $counts[$type];
            }
        }

        return ['total' => array_sum($ordered), 'counts' => $ordered];
    }

    /**
     * $extra questions shared among $takers, in proportion to what they
     * already have (evenly when they have none).
     *
     * @param  array<string, int>  $counts
     * @param  list<string>  $takers
     * @return array<string, int>
     */
    private function spread(array $counts, array $takers, int $extra): array
    {
        $weights = array_map(fn ($t) => max(1, $counts[$t] ?? 0), $takers);
        $sum = array_sum($weights);
        $given = 0;
        $shares = [];
        foreach ($takers as $i => $t) {
            $exact = $extra * $weights[$i] / $sum;
            $shares[$t] = (int) floor($exact);
            $given += $shares[$t];
        }
        foreach ($takers as $t) {
            if ($given >= $extra) {
                break;
            }
            $shares[$t]++;
            $given++;
        }
        foreach ($shares as $t => $n) {
            $counts[$t] = ($counts[$t] ?? 0) + $n;
        }

        return $counts;
    }

    /** The teacher's finished tests, newest first – the ones a new test may be modelled on. */
    private function tests(User $user): Collection
    {
        return $user->questionSets()
            ->where('status', QuestionSet::STATUS_COMPLETED)
            ->has('questions')
            ->latest()
            ->limit(300)
            ->get(['id', 'title', 'created_at']);
    }

    /**
     * The one earlier test the sentence points at: the model's words for it
     * ("Kəsrlər"), else the words before "kimi"/"bənzər". A title merely
     * written out is not enough – "Kvadratik funksiya, 15 sual" names a topic,
     * not the test of that name. Ə/e, ı/i (and the other Azerbaijani letters), case
     * and punctuation aside. Of several that fit, the shortest title – the
     * closest – and of equals the newest.
     */
    public function matchReference(string $phrase, string $text, Collection $tests): Collection
    {
        if ($tests->isEmpty()) {
            return collect();
        }

        $closest = fn (Collection $hits) => $hits->reduce(
            fn ($best, $t) => ! $best || mb_strlen($t->title) < mb_strlen($best->title) ? $t : $best,
        );

        $named = self::fold($phrase);
        if (mb_strlen($named) >= 3) {
            $hit = $closest($tests->filter(function ($t) use ($named) {
                $title = self::fold($t->title);

                return $title !== '' && (str_contains(" {$title}", " {$named}") || str_contains(" {$named} ", " {$title} "));
            }));
            if ($hit) {
                return collect([$hit]);
            }
        }

        $said = ' '.self::fold($text).' ';
        if (preg_match_all('/ (kimi|benzer|like|как) /u', $said, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [, $offset]) {
                $words = explode(' ', trim(substr($said, 0, $offset)));
                while ($words && preg_match('/^(test|imtahan|sinaq)/u', end($words))) {
                    array_pop($words);
                }
                for ($k = min(4, count($words)); $k >= 1; $k--) {
                    $words2 = implode(' ', array_slice($words, -$k));
                    if (mb_strlen($words2) < 4) {
                        continue;
                    }
                    $hit = $closest($tests->filter(fn ($t) => str_contains(' '.self::fold($t->title), " {$words2}")));
                    if ($hit) {
                        return collect([$hit]);
                    }
                }
            }
        }

        return collect();
    }

    /** Lower case, Azerbaijani letters folded to Latin, punctuation to single spaces. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ə' => 'e', 'ı' => 'i', 'ö' => 'o', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', "\u{0307}" => '']);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';

        return trim($s);
    }
}
