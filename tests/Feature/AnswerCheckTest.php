<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\AnswerChecker;
use App\Services\PythonRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * The answer key is checked after generation: Python output questions are
 * run and their key fixed, other closed questions are solved again and a
 * confident disagreement flagged for the teacher, and explanations that
 * think aloud are rewritten. None of it can fail the exam.
 */
class AnswerCheckTest extends TestCase
{
    use RefreshDatabase;

    /** Test 62, question 13 in production: the code prints 9, the key said 11 and no option was 9. */
    private const COUNT_CODE = "count = 0\nfor i in range(1, 10):\n    if i % 3 == 0:\n        count += 1\n    elif i % 2 == 0:\n        continue\n    else:\n        count += 2\nprint(count)";

    private const RAMBLING = 'i=1: count=2. i=2: continue. i=3: count=3. Wait, let me re-check. i=4 continue, i=5 count=5... '
        .'Oh, my bad, I miscalculated. Ah, the correct answer is 11.';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
    }

    private function needsPython(): void
    {
        if ((app(PythonRunner::class)->run('print(1)')['status'] ?? null) !== 'ok') {
            $this->markTestSkipped('python3 is not available here.');
        }
    }

    private static function question(array $q): array
    {
        return array_merge([
            'passage' => '', 'pairs' => [], 'accept' => [], 'explanation' => 'Short reason.',
            'bloom' => 'apply', 'difficulty' => 'medium', 'skill' => 'analysis', 'points' => 1,
        ], $q);
    }

    /**
     * Fake OpenRouter: the exam call returns $questions, the key-check call
     * is answered by $review (given the items it was sent), or fails.
     *
     * @param  (callable(array): array)|null  $review
     */
    private function fakeAi(array $questions, ?callable $review, int $reviewStatus = 200): void
    {
        Http::fake(function (Request $request) use ($questions, $review, $reviewStatus) {
            $data = $request->data();
            if (($data['response_format']['json_schema']['name'] ?? null) === 'key_check') {
                if ($review === null || $reviewStatus !== 200) {
                    return Http::response(['error' => ['message' => 'down']], $reviewStatus);
                }
                $sent = json_decode($data['messages'][1]['content'], true);

                return Http::response(['choices' => [['message' => ['content' => json_encode($review($sent), JSON_UNESCAPED_UNICODE)]]]]);
            }

            return Http::response([
                'model' => 'test-model',
                'choices' => [['message' => ['content' => json_encode(
                    ['language' => 'Azerbaijani', 'questions' => array_map(self::question(...), $questions)],
                    JSON_UNESCAPED_UNICODE,
                )]]],
            ]);
        });
    }

    private function generate(int $mcq): QuestionSet
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'title' => 'Python',
            'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_PROCESSING,
            'num_mcq' => $mcq,
            'num_open' => 0,
            'blueprint' => ['counts' => ['mcq' => $mcq]],
        ]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        return $set->fresh()->load('questions');
    }

    /** The letter of $text among the options of the solve item $item. */
    private static function letterOf(array $item, string $text): string
    {
        return (string) array_search($text, $item['options'], true);
    }

    // ---- the runner ----

    public function test_the_runner_refuses_what_could_escape_and_stops_a_loop(): void
    {
        $this->needsPython();
        $runner = app(PythonRunner::class);

        foreach ([
            'import os',
            'from subprocess import run',
            'print(().__class__.__bases__)',
            'open("/etc/passwd")',
            'eval("1 + 1")',
            'exec("x = 1")',
            'getattr(print, "x")',
            "g = (i for i in [1])\nprint(g.gi_frame.f_back)",
            'print("{0.__class__}".format(1))',
            "with x as y:\n    pass",
        ] as $code) {
            $this->assertSame('rejected', $runner->run($code)['status'] ?? null, $code);
        }
        $this->assertSame('unsupported', $runner->run('x = input()')['status']);

        $started = microtime(true);
        $loop = $runner->run("while True:\n    pass");
        $this->assertContains($loop['status'] ?? null, ['timeout', 'limit']);
        $this->assertLessThan(5, microtime(true) - $started);

        $ok = $runner->run(self::COUNT_CODE);
        $this->assertSame(['status' => 'ok', 'stdout' => "9\n", 'error' => null, 'value' => null], $ok);
        $this->assertSame('TypeError', $runner->run('print(1 + "a")')['error']);
    }

    public function test_a_final_value_named_in_the_prompt_is_checked(): void
    {
        $this->needsPython();
        $q = app(AnswerChecker::class)->runCode([
            'type' => 'fill_blank',
            'prompt' => "Kod icra olunduqdan sonra `nums` siyahısının son vəziyyəti ____ olacaq.\n```python\nnums = [3, 1]\nnums.append(2)\nnums.sort()\n```",
            'options' => [],
            'answer' => '[3, 1, 2]',
            'meta' => ['accept' => ['[3,1,2]']],
        ], $note);

        $this->assertSame('[1, 2, 3]', $q['answer']);
        $this->assertArrayNotHasKey('accept', $q['meta']);
        $this->assertTrue($q['meta']['key_fixed']);
        $this->assertNotNull($note);
    }

    // ---- the job ----

    public function test_the_production_example_is_fixed_from_11_to_9(): void
    {
        $this->needsPython();
        $this->fakeAi([[
            'type' => 'mcq',
            'prompt' => "Aşağıdakı kod icra olunduqda ekrana nə çap olunacaq?\n```python\n".self::COUNT_CODE."\n```",
            'options' => ['11', '12', '10', '13'],
            'answer' => '11',
            'explanation' => self::RAMBLING,
        ]], function (array $sent) {
            // Already settled by running it: only its explanation is asked for, with the real output.
            $this->assertSame([], $sent['solve']);
            $this->assertSame('9', $sent['explain'][0]['answer']);
            $this->assertStringContainsString('9', $sent['explain'][0]['checked']);

            return ['solved' => [], 'explained' => [['id' => 0, 'explanation' => '3 və 9 üçün 1, 1, 5, 7 üçün 2 əlavə olunur: 2 + 8 = 9... yəni 9.']]];
        });

        $q = $this->generate(1)->questions->first();

        $this->assertSame('9', $q->answer);
        $this->assertContains('9', $q->options);
        $this->assertContains('11', $q->options, 'the old key stays as a distractor');
        $this->assertNotContains('13', $q->options, 'the distractor furthest from 9 made room');
        $this->assertCount(4, $q->options);
        $this->assertSame('run', $q->meta['verified']);
        $this->assertTrue($q->meta['key_fixed']);
        $this->assertStringStartsWith('3 və 9', $q->explanation);
    }

    public function test_an_error_question_keyed_right_stays(): void
    {
        $this->needsPython();
        $this->fakeAi([[
            'type' => 'mcq',
            'prompt' => "Bu kod icra olunduqda hansı xəta baş verəcək?\n```python\nx = 5\nprint(x + \"5\")\n```",
            'options' => ['TypeError', 'ValueError', 'NameError', 'SyntaxError'],
            'answer' => 'TypeError',
        ]], fn () => $this->fail('nothing is left to ask the model'));

        $q = $this->generate(1)->questions->first();

        $this->assertSame('TypeError', $q->answer);
        $this->assertSame('run', $q->meta['verified']);
        $this->assertArrayNotHasKey('key_fixed', $q->meta);
        $this->assertSame('Short reason.', $q->explanation);
    }

    public function test_a_confident_disagreement_is_flagged_not_applied(): void
    {
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => 'Azərbaycanın paytaxtı hansı şəhərdir?', 'options' => ['Bakı', 'Gəncə', 'Şəki', 'Quba'], 'answer' => 'Gəncə'],
            ['type' => 'mcq', 'prompt' => '2 + 2 = ?', 'options' => ['3', '4', '5', '6'], 'answer' => '4'],
        ], function (array $sent) {
            // The key is never shown.
            $this->assertStringNotContainsString('answer', json_encode($sent['solve']));
            $byQuestion = collect($sent['solve'])->keyBy('question');

            return ['solved' => [
                ['id' => $byQuestion['Azərbaycanın paytaxtı hansı şəhərdir?']['id'], 'work' => '', 'answer' => self::letterOf($byQuestion['Azərbaycanın paytaxtı hansı şəhərdir?'], 'Bakı'), 'confidence' => 'high', 'explanation' => ''],
                ['id' => $byQuestion['2 + 2 = ?']['id'], 'work' => '', 'answer' => self::letterOf($byQuestion['2 + 2 = ?'], '4'), 'confidence' => 'high', 'explanation' => ''],
            ], 'explained' => []];
        });

        $questions = $this->generate(2)->questions->keyBy('prompt');
        $capital = $questions['Azərbaycanın paytaxtı hansı şəhərdir?'];

        $this->assertSame('Gəncə', $capital->answer, 'the key is the teacher\'s call');
        $this->assertTrue($capital->meta['check_key']);
        $this->assertStringContainsString('Bakı', $capital->meta['key_suggestion']);
        $this->assertArrayNotHasKey('check_key', $questions['2 + 2 = ?']->meta);
    }

    public function test_a_question_with_several_right_options_never_reaches_the_teacher(): void
    {
        $faiz = 'Aşağıdakı faizlərdən hansı ən böyükdür?';
        $reviews = 0;
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => $faiz, 'options' => ['30%', '0.3 hissə', '1/4 hissə', '15%-dən iki dəfə çox'], 'answer' => '0.3 hissə'],
            ['type' => 'mcq', 'prompt' => '2 + 2 = ?', 'options' => ['3', '4', '5', '6'], 'answer' => '4'],
        ], function (array $sent) use ($faiz, &$reviews) {
            $reviews++;
            $solved = [];
            foreach ($sent['solve'] as $item) {
                $solved[] = $item['question'] === $faiz
                    ? ['id' => $item['id'], 'work' => '', 'answer' => self::letterOf($item, '30%'), 'also_correct' => [self::letterOf($item, '0.3 hissə'), self::letterOf($item, '15%-dən iki dəfə çox')], 'confidence' => 'high', 'explanation' => '']
                    : ['id' => $item['id'], 'work' => '', 'answer' => self::letterOf($item, '4'), 'also_correct' => [], 'confidence' => 'high', 'explanation' => ''];
            }

            return ['solved' => $solved, 'explained' => []];
        });

        $prompts = $this->generate(2)->questions->pluck('prompt')->all();

        // Replaced once; the replacement was just as bad here, so it went too.
        $this->assertSame(['2 + 2 = ?'], $prompts);
        $this->assertSame(2, $reviews, 'the replacement is checked as well');
    }

    public function test_a_rambling_explanation_is_replaced(): void
    {
        $this->fakeAi([[
            'type' => 'mcq', 'prompt' => '7 · 8 = ?', 'options' => ['54', '56', '58', '64'], 'answer' => '56',
            'explanation' => '7·8 = 54. Wait, let me re-check: 7·8 = 56. Hmm, yes 56.',
        ]], function (array $sent) {
            $this->assertTrue($sent['solve'][0]['explain']);

            return ['solved' => [[
                'id' => $sent['solve'][0]['id'], 'work' => '7·8 = 56', 'answer' => self::letterOf($sent['solve'][0], '56'),
                'confidence' => 'high', 'explanation' => '7 · 8 = 56; 54 isə 6 · 9-dur.',
            ]], 'explained' => []];
        });

        $q = $this->generate(1)->questions->first();

        $this->assertSame('56', $q->answer);
        $this->assertSame('7 · 8 = 56; 54 isə 6 · 9-dur.', $q->explanation);
        $this->assertArrayNotHasKey('check_key', $q->meta);
    }

    public function test_a_failing_checker_never_fails_the_exam(): void
    {
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => '7 · 8 = ?', 'options' => ['54', '56', '58', '64'], 'answer' => '56', 'explanation' => self::RAMBLING],
            ['type' => 'mcq', 'prompt' => "Nə çap olunacaq?\n```python\nprint(2 * 3)\n```", 'options' => ['5', '6', '8', '9'], 'answer' => '5'],
        ], null, 500);
        $this->mock(PythonRunner::class)->shouldReceive('run')->once()->andThrow(new RuntimeException('boom'));

        $set = $this->generate(2);
        $questions = $set->questions->keyBy('prompt');

        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertCount(2, $set->questions);
        $this->assertSame('56', $questions['7 · 8 = ?']->answer);
        // Better none than one arguing with its own key.
        $this->assertNull($questions['7 · 8 = ?']->explanation);
        $this->assertSame('Short reason.', $questions["Nə çap olunacaq?\n```python\nprint(2 * 3)\n```"]->explanation);
    }

    // ---- the editor ----

    public function test_saving_a_changed_answer_settles_the_flag(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_COMPLETED]);
        $q = $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => 'Paytaxt?', 'options' => ['Bakı', 'Gəncə'], 'answer' => 'Gəncə',
            'points' => 1, 'meta' => ['bloom' => 'remember', 'check_key' => true, 'key_suggestion' => 'A) Bakı'],
        ]);
        $save = fn (string $answer) => $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [[
            'id' => $q->id, 'type' => 'mcq', 'prompt' => 'Paytaxt?', 'options' => ['Bakı', 'Gəncə'], 'answer' => $answer,
            'meta' => $q->fresh()->meta, 'points' => 1,
        ]]])->assertOk();

        $save('Gəncə');
        $this->assertTrue($q->fresh()->meta['check_key'], 'an unrelated save keeps it');

        $save('Bakı');
        $this->assertSame(['bloom' => 'remember'], $q->fresh()->meta);
    }
}
