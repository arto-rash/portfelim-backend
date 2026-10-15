<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Support\InlinePictures;
use App\Support\QuestionGrading;
use App\Support\MusicMath;
use App\Support\VennMath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads one student's written test from photos and grades it.
 *
 * With the teacher's own test, the AI only reads: which letter was marked,
 * what was written — in the test's printed order and lettering — and judges
 * written answers against the key. Choices are graded here, by the key, the
 * same way an online attempt is (QuestionGrading). With a test made
 * elsewhere there is no key: the AI reads the questions too, works out the
 * answers itself and grades by them; those grades say so ("ai").
 */
class PaperReader
{
    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /**
     * @param  list<string>  $jpegs  the pages, in order
     * @return array{student_name: string, quality: string, model: string, items: list<array<string, mixed>>, score: float, max: float}
     */
    public function read(array $jpegs, ?QuestionSet $set, string $language, ?string $model = null): array
    {
        $model ??= (string) config('services.openrouter.vision_model');
        $questions = $set ? $this->questionsFor($set) : null;
        $raw = $this->ask($jpegs, $questions, $language, $model);

        $items = $set ? $this->gradeByKey($set, $raw['answers']) : $this->gradeByAi($raw['answers']);

        return [
            'student_name' => trim((string) ($raw['student_name'] ?? '')),
            'quality' => ($raw['quality'] ?? 'good') === 'poor' ? 'poor' : 'good',
            'model' => $raw['model'],
            'items' => $items,
            'score' => round(array_sum(array_column($items, 'earned')), 2),
            'max' => round(array_sum(array_column($items, 'max')), 2),
        ];
    }

    /** Whether a reading is shaky enough to ask a stronger model. */
    public static function doubtful(array $result): bool
    {
        if ($result['quality'] === 'poor' || $result['items'] === []) {
            return true;
        }
        $low = count(array_filter($result['items'], fn ($i) => ($i['confidence'] ?? 1) < 0.6));

        return $low / count($result['items']) > 0.2;
    }

    /**
     * The test as the student saw it on paper: numbered in order, choices
     * lettered in their printed order (matching's right column and ordering's
     * items in their printed shuffle).
     *
     * @return list<array<string, mixed>>
     */
    private function questionsFor(QuestionSet $set): array
    {
        return $set->questions->values()->map(function (Question $q, int $i) {
            $row = ['n' => $i + 1, 'type' => $q->type, 'question' => $this->plain($q->prompt), 'points' => $q->points];
            // Written into the parts of a printed Venn diagram: read part by part.
            if ($q->type === Question::TYPE_OPEN && ! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn') {
                $row['answer_form'] = 'what the student wrote in each part of the diagram, part by part: '.implode('; ', array_map(fn ($r) => VennMath::regionName($q->figure, $r).': …', VennMath::regions($q->figure)));
            }
            // Notes written on the printed stave, keyboard or chord box: read them out in note form.
            $music = $q->meta['music_input'] ?? null;
            if ($q->type === Question::TYPE_FILL_BLANK && in_array($music, MusicMath::INPUTS, true)) {
                $row['answer_form'] = $music === 'guitar'
                    ? 'the places the student marked on the chord box as string:fret, e.g. "5:3 4:2"'
                    : 'the notes the student wrote or marked, as letter + accidental + octave (middle C is C4), in order, e.g. "G4" or "C4 E4 G4"; notes sounded together joined by "+"';
            }
            $opts = $q->options ?? [];
            switch ($q->type) {
                case Question::TYPE_MCQ:
                case Question::TYPE_TRUE_FALSE:
                    $row['options'] = $this->lettered(array_map(fn ($o) => $this->plain((string) $o), $opts));
                    break;
                case Question::TYPE_MATCHING:
                    $shown = $q->shuffledIndexes(count($opts));
                    $row['left'] = array_map(fn ($p, $k) => ($k + 1).'. '.$this->plain((string) ($p['l'] ?? '')), $opts, array_keys($opts));
                    $row['right'] = $this->lettered(array_map(fn ($c) => $this->plain((string) ($opts[$c]['r'] ?? '')), $shown));
                    break;
                case Question::TYPE_ORDERING:
                    $shown = $q->shuffledIndexes(count($opts));
                    $row['items'] = $this->lettered(array_map(fn ($c) => $this->plain((string) ($opts[$c] ?? '')), $shown));
                    break;
                default:
                    // Written answers are judged against the key by the AI.
                    $row['key'] = $this->plain((string) $q->answer);
                    $accept = (array) ($q->meta['accept'] ?? []);
                    if ($accept) {
                        $row['also_accepted'] = array_values(array_filter($accept, 'is_string'));
                    }
            }

            return $row;
        })->all();
    }

    /**
     * Grades what was read against the test's key.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function gradeByKey(QuestionSet $set, array $rows): array
    {
        $byN = [];
        foreach ($rows as $r) {
            $byN[(int) ($r['n'] ?? 0)] = $r;
        }
        $items = [];
        foreach ($set->questions->values() as $i => $q) {
            $r = $byN[$i + 1] ?? [];
            $said = trim((string) ($r['student_answer'] ?? ''));
            $item = [
                'n' => $i + 1,
                'qid' => $q->id,
                'type' => $q->type,
                'question' => mb_substr($this->plain($q->prompt), 0, 300),
                'student_answer' => $said,
                'max' => (float) $q->points,
                'confidence' => round(max(0, min(1, (float) ($r['confidence'] ?? 0.5))), 2),
                'by' => 'key',
                'note' => mb_substr(trim((string) ($r['note'] ?? '')), 0, 300),
            ];
            $items[] = array_merge($item, self::grade($q, $said, $r));
        }

        return $items;
    }

    /**
     * One question of the teacher's test, graded from what the student
     * answered (as read, or as the teacher corrected it): the answer in the
     * grader's format, the points, and the correct answer to show.
     *
     * @param  array<string, mixed>  $ai  the AI's judgement of a written answer
     * @return array{answer: mixed, earned: float, correct_answer: string, options?: list<string>, by?: string}
     */
    public static function grade(Question $q, string $said, array $ai = []): array
    {
        $opts = $q->options ?? [];
        switch ($q->type) {
            case Question::TYPE_MCQ:
            case Question::TYPE_TRUE_FALSE:
                $letter = strtoupper(mb_substr(preg_replace('/[^A-Ha-h]/', '', $said), 0, 1));
                $index = $letter !== '' ? array_search($letter, self::LETTERS, true) : false;
                $answer = $index === false || $index >= count($opts) ? null : $index;
                $right = QuestionGrading::correctIndex($q);

                return [
                    'answer' => $answer,
                    'earned' => QuestionGrading::score($q, $answer),
                    'correct_answer' => $right === null ? '' : self::LETTERS[$right],
                    'options' => array_slice(self::LETTERS, 0, count($opts)),
                ];

            case Question::TYPE_MATCHING:
                $n = count($opts);
                $answer = array_fill(0, $n, -1);
                preg_match_all('/(\d+)\s*[-–—:=.)]\s*([A-Ha-h])/u', $said, $m, PREG_SET_ORDER);
                foreach ($m as [, $row, $letter]) {
                    $k = (int) $row - 1;
                    if ($k >= 0 && $k < $n) {
                        $answer[$k] = (int) array_search(strtoupper($letter), self::LETTERS, true);
                    }
                }
                $shown = array_flip($q->shuffledIndexes($n));

                return [
                    'answer' => $answer,
                    'earned' => QuestionGrading::score($q, $answer),
                    'correct_answer' => implode(', ', array_map(fn ($k) => ($k + 1).'-'.self::LETTERS[$shown[$k]], range(0, $n - 1))),
                ];

            case Question::TYPE_ORDERING:
                $n = count($opts);
                $place = [];
                preg_match_all('/([A-Ha-h])\s*[-–—:=]\s*(\d+)/u', $said, $m, PREG_SET_ORDER);
                foreach ($m as [, $letter, $pos]) {
                    $place[(int) $pos - 1] = (int) array_search(strtoupper($letter), self::LETTERS, true);
                }
                ksort($place);
                $answer = count($place) === $n ? array_values($place) : [];
                $shown = array_flip($q->shuffledIndexes($n));

                return [
                    'answer' => $answer,
                    'earned' => QuestionGrading::score($q, $answer),
                    'correct_answer' => implode(', ', array_map(fn ($c) => self::LETTERS[$shown[$c]].'='.($c + 1), range(0, $n - 1))),
                ];

            case Question::TYPE_FILL_BLANK:
                $earned = QuestionGrading::score($q, $said);
                $by = 'key';
                // Handwriting rarely matches the key letter for letter ("2,5" for "2.5"): the AI's sure judgement counts.
                if ($earned <= 0 && $said !== '' && ($ai['is_correct'] ?? false) && (float) ($ai['confidence'] ?? 0) >= 0.7) {
                    $earned = (float) $q->points;
                    $by = 'ai';
                }

                $shown = in_array($music = $q->meta['music_input'] ?? null, MusicMath::INPUTS, true) ? MusicMath::answerLabel($music, (string) $q->answer) : (string) $q->answer;

                return ['answer' => $earned > 0 ? (string) $q->answer : $said, 'earned' => $earned, 'correct_answer' => $shown, 'by' => $by];

            default:
                $earned = round(max(0, min((float) $q->points, (float) ($ai['earned'] ?? 0))), 2);

                return ['answer' => $said, 'earned' => $said === '' ? 0.0 : $earned, 'correct_answer' => mb_substr((string) $q->answer, 0, 300), 'by' => 'ai'];
        }
    }

    /**
     * A test made elsewhere: the AI's own answers and judgement, kept within bounds.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function gradeByAi(array $rows): array
    {
        $items = [];
        foreach (array_values($rows) as $i => $r) {
            $max = max(0.5, min(100, (float) ($r['max_points'] ?? 1)));
            $said = trim((string) ($r['student_answer'] ?? ''));
            $items[] = [
                'n' => (int) ($r['n'] ?? $i + 1) ?: $i + 1,
                'type' => 'unknown',
                'question' => mb_substr(trim((string) ($r['question'] ?? '')), 0, 300),
                'student_answer' => $said,
                'correct_answer' => mb_substr(trim((string) ($r['correct_answer'] ?? '')), 0, 300),
                'earned' => $said === '' ? 0.0 : round(max(0, min($max, (float) ($r['earned'] ?? (($r['is_correct'] ?? false) ? $max : 0)))), 2),
                'max' => $max,
                'confidence' => round(max(0, min(1, (float) ($r['confidence'] ?? 0.5))), 2),
                'by' => 'ai',
                'note' => mb_substr(trim((string) ($r['note'] ?? '')), 0, 300),
            ];
        }

        return $items;
    }

    /**
     * The call itself.
     *
     * @param  list<array<string, mixed>>|null  $questions  null: a test made elsewhere
     * @return array{answers: list<array<string, mixed>>, student_name?: string, quality?: string, model: string}
     */
    private function ask(array $jpegs, ?array $questions, string $language, string $model): array
    {
        $key = config('services.openrouter.key');
        if (empty($key)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set.');
        }

        $common = <<<TXT
The photos show ONE student's handwritten work, page by page. Read it carefully, as a careful teacher would.
- A choice is the option the student circled, ticked, crossed, underlined or wrote; if they changed their mind, take the final one; a crossed-out mark does not count. Report the letter.
- Transcribe written answers as written (formulas as plain text like x^2+1). Do not fix the student's mistakes.
- No answer: student_answer "".
- confidence: how sure you are of what you READ (0..1) — low for messy, faint or cut-off writing.
- note: a few words in {$language} only when useful to the teacher (e.g. "two options circled", "answer unclear"); otherwise "".
- student_name: the name written on the paper, or "".
- quality: "poor" if pages are blurry, cut off or too dark to read well, else "good".
TXT;

        if ($questions !== null) {
            $prompt = $common."\n\n".<<<'TXT'
The test is below, as printed (numbered, choices lettered). Return one entry per question n:
- multiple choice / true-false: student_answer = the letter, e.g. "B".
- matching: pairs of item number and the chosen letter, e.g. "1-B, 2-A, 3-C".
- ordering: the number the student wrote next to each lettered item, e.g. "A=2, B=1, C=3".
- fill-in and open (written) answers: the text written; judge it against "key" (meaning, not wording; an equal number in another form is correct): is_correct, earned (0..points, partial credit allowed for open answers).
For choice questions set is_correct false and earned 0 — they are graded by the key separately. correct_answer: "". question: "".

TEST:
TXT.json_encode($questions, JSON_UNESCAPED_UNICODE);
        } else {
            $prompt = $common."\n\n".<<<'TXT'
This test is not from our system: there is no answer key. For every question on the paper, in printed order:
- n: its number; question: a short version of it (one line).
- student_answer: what the student answered (letter for a choice, text for written).
- correct_answer: the correct answer — work it out yourself, carefully.
- is_correct, and earned out of max_points (use the points printed on the paper, else 1; partial credit for written answers).
TXT;
        }

        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($jpegs as $jpeg) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)]];
        }

        $answer = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'n' => ['type' => 'integer'],
                'question' => ['type' => 'string'],
                'student_answer' => ['type' => 'string'],
                'correct_answer' => ['type' => 'string'],
                'is_correct' => ['type' => 'boolean'],
                'earned' => ['type' => 'number'],
                'max_points' => ['type' => 'number'],
                'confidence' => ['type' => 'number'],
                'note' => ['type' => 'string'],
            ],
            'required' => ['n', 'question', 'student_answer', 'correct_answer', 'is_correct', 'earned', 'max_points', 'confidence', 'note'],
        ];
        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $content]],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'paper',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'student_name' => ['type' => 'string'],
                            'quality' => ['type' => 'string', 'enum' => ['good', 'poor']],
                            'answers' => ['type' => 'array', 'items' => $answer],
                        ],
                        'required' => ['student_name', 'quality', 'answers'],
                    ],
                ],
            ],
            // Reading, not reasoning: the "thinking" step is what makes a page cost several times more.
            'reasoning' => ['effort' => $questions !== null ? 'low' : 'medium'],
            'max_tokens' => min(16000, 1500 + 250 * max(10, count($questions ?? []) ?: 30)),
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$key,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(15)->timeout(240)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('The AI took too long to read the paper.');
        }
        if ($response->failed()) {
            throw new RuntimeException('Reading failed: '.($response->json('error.message') ?? $response->status()));
        }
        $text = (string) $response->json('choices.0.message.content');
        $parsed = json_decode(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)) ?? '', true);
        if (! is_array($parsed) || ! is_array($parsed['answers'] ?? null)) {
            throw new RuntimeException('The AI did not return a reading.');
        }

        return $parsed + ['model' => (string) ($response->json('model') ?? $model)];
    }

    /** @param  list<string>  $texts  @return array<string, string> */
    private function lettered(array $texts): array
    {
        $out = [];
        foreach (array_values($texts) as $i => $t) {
            $out[self::LETTERS[$i] ?? (string) ($i + 1)] = $t;
        }

        return $out;
    }

    /** Question text without markup: what the student saw, in words. */
    private function plain(?string $s): string
    {
        $s = InlinePictures::describe((string) $s);
        $s = strip_tags(str_replace(['**', '`'], '', $s));

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
