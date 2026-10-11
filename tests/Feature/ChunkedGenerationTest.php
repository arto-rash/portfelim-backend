<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A longer exam is planned first (one line per question, by the small
 * model), then written in parallel parts that each get their own items.
 * The old single call stays as the fallback, and the job reports where it
 * has got to in `progress`.
 */
class ChunkedGenerationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{kind: string, data: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.interpret_model' => 'test-lite',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
    }

    private static function reply(array $content, int $status = 200): PromiseInterface
    {
        return Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => json_encode($content, JSON_UNESCAPED_UNICODE)]]]], $status);
    }

    private static function question(string $type, string $prompt): array
    {
        return [
            'type' => $type, 'prompt' => $prompt, 'passage' => '', 'pairs' => [], 'accept' => [],
            'options' => $type === 'mcq' ? ["{$prompt} a", "{$prompt} b", "{$prompt} c", "{$prompt} d"] : [],
            'answer' => $type === 'mcq' ? "{$prompt} a" : 'model answer',
            'explanation' => 'Short reason.', 'bloom' => 'apply', 'difficulty' => 'medium', 'skill' => 'analysis', 'points' => 1,
        ];
    }

    /**
     * Fake OpenRouter. The outline call answers with $outline (or fails when
     * null); each exam call writes exactly the items it was given (or, with
     * none, $single); $fail(its own items' text, attempt) may fail an exam call; the key
     * check answers with nothing to fix.
     *
     * @param  list<array{type: string, subtopic: string, idea: string}>|null  $outline
     * @param  list<array<string, mixed>>  $single
     */
    private function fakeAi(?array $outline, array $single = [], ?callable $fail = null): void
    {
        $tries = [];
        Http::fake(function (Request $request) use ($outline, $single, $fail, &$tries) {
            $data = $request->data();
            $name = $data['response_format']['json_schema']['name'] ?? null;
            $this->sent[] = ['kind' => (string) $name, 'data' => $data];

            if ($name === 'exam_outline') {
                return $outline === null ? Http::response(['error' => ['message' => 'down']], 500) : self::reply(['items' => $outline]);
            }
            if ($name === 'key_check') {
                return self::reply(['solved' => [], 'explained' => []]);
            }

            $text = (string) $data['messages'][1]['content'][0]['text'];
            $mine = Str::before($text, 'The other parts');
            $tries[$text] = ($tries[$text] ?? 0) + 1;
            if ($fail !== null && $fail($mine, $tries[$text])) {
                return Http::response(['error' => ['message' => 'overloaded']], 502);
            }
            preg_match_all('/^\d+\. \[(\w+)\] (.+)$/m', $mine, $m, PREG_SET_ORDER);
            $questions = $m === [] ? $single : array_map(fn ($row) => self::question($row[1], $row[2]), $m);

            return self::reply(['language' => 'Azerbaijani', 'questions' => $questions]);
        });
    }

    private static function outline(array $counts, string $tag = 'idea'): array
    {
        $items = [];
        foreach ($counts as $type => $n) {
            for ($i = 1; $i <= $n; $i++) {
                $items[] = ['type' => $type, 'subtopic' => "{$type} part", 'idea' => "{$tag} {$type} {$i}"];
            }
        }

        return $items;
    }

    private function processingSet(array $counts, array $extra = []): QuestionSet
    {
        return QuestionSet::create(array_merge([
            'user_id' => User::factory()->create()->id, 'title' => 'Fotosintez', 'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_PROCESSING, 'num_mcq' => $counts['mcq'] ?? 0, 'num_open' => $counts['open'] ?? 0,
            'blueprint' => ['counts' => $counts], 'credits_spent' => 0,
        ], $extra));
    }

    private function kinds(string $kind): array
    {
        return array_values(array_filter($this->sent, fn ($s) => $s['kind'] === $kind));
    }

    public function test_a_longer_exam_is_planned_then_written_in_parallel_parts(): void
    {
        $counts = ['mcq' => 8, 'open' => 4];
        $this->fakeAi(self::outline($counts));
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertNull($set->progress);
        $this->assertSame(['mcq' => 8, 'open' => 4], $set->blueprint['produced_counts']);
        // In the planned order: the parts are merged back in sequence.
        $this->assertSame(
            array_column(self::outline($counts), 'idea'),
            array_map(fn ($p) => Str::after($p, '– '), $set->questions()->orderBy('position')->pluck('prompt')->all()),
        );

        $this->assertCount(1, $this->kinds('exam_outline'));
        $this->assertSame('test-lite', $this->kinds('exam_outline')[0]['data']['model']);
        $parts = $this->kinds('exam');
        $this->assertCount(3, $parts, '12 questions → 3 parts of 4');
        foreach ($parts as $part) {
            $text = $part['data']['messages'][1]['content'][0]['text'];
            $this->assertStringContainsString('write EXACTLY these 4 questions', $text);
            $this->assertStringContainsString('The other parts of the exam', $text);
        }
        foreach ($set->questions()->where('type', 'mcq')->get() as $q) {
            $this->assertContains($q->answer, $q->options);
        }
    }

    public function test_a_failed_part_is_asked_once_more(): void
    {
        $counts = ['mcq' => 10];
        // The part holding "idea mcq 1" fails the first time only.
        $this->fakeAi(self::outline($counts), fail: fn ($mine, $attempt) => preg_match('/idea mcq 1$/m', $mine) === 1 && $attempt === 1);
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(10, $set->questions()->count());
        $this->assertCount(3, $this->kinds('exam'), '2 parts + 1 retry');
    }

    public function test_a_part_that_fails_twice_is_topped_up_by_the_mix(): void
    {
        $counts = ['mcq' => 10];
        $this->fakeAi(
            self::outline($counts),
            single: array_map(fn ($i) => self::question('mcq', "top-up {$i}"), range(1, 5)),
            fail: fn ($mine) => preg_match('/idea mcq 1$/m', $mine) === 1,
        );
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(10, $set->questions()->count());
        $this->assertSame(5, $set->questions()->where('prompt', 'like', 'top-up%')->count());
    }

    public function test_without_a_plan_the_exam_is_written_in_one_call(): void
    {
        $counts = ['mcq' => 6];
        $this->fakeAi(null, array_map(fn ($i) => self::question('mcq', "Q{$i}"), range(1, 6)));
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(6, $set->questions()->count());
        $exam = $this->kinds('exam');
        $this->assertCount(1, $exam);
        $this->assertStringNotContainsString('write EXACTLY these', $exam[0]['data']['messages'][1]['content'][0]['text']);
    }

    public function test_a_plan_far_too_short_is_not_used(): void
    {
        $counts = ['mcq' => 10];
        $this->fakeAi(array_slice(self::outline($counts), 0, 3), array_map(fn ($i) => self::question('mcq', "Q{$i}"), range(1, 10)));
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $this->assertSame(10, $set->questions()->count());
        $this->assertCount(1, $this->kinds('exam'));
    }

    public function test_short_and_reading_block_exams_skip_the_plan(): void
    {
        $this->fakeAi(self::outline(['mcq' => 8]), array_map(fn ($i) => self::question('mcq', "Q{$i}"), range(1, 8)));

        GenerateExamJob::dispatchSync($this->processingSet(['mcq' => 4])->id, 'Azerbaijani');
        GenerateExamJob::dispatchSync($this->processingSet(['mcq' => 8], [
            'blueprint' => ['counts' => ['mcq' => 8], 'use_passage' => true, 'passage_count' => 3],
        ])->id, 'Azerbaijani');

        $this->assertCount(0, $this->kinds('exam_outline'));
        $this->assertCount(2, $this->kinds('exam'));
    }

    public function test_the_second_variant_is_planned_knowing_the_first(): void
    {
        $counts = ['mcq' => 6];
        $this->fakeAi(self::outline($counts));
        $group = (string) Str::uuid();
        $one = $this->processingSet($counts, ['group_id' => $group, 'variant_number' => 1]);
        $two = $this->processingSet($counts, ['group_id' => $group, 'variant_number' => 2]);

        GenerateExamJob::dispatchSync($one->id, 'Azerbaijani');
        GenerateExamJob::dispatchSync($two->id, 'Azerbaijani');

        [$first, $second] = $this->kinds('exam_outline');
        $this->assertStringContainsString('VARIANT 1 of 2', $first['data']['messages'][0]['content']);
        $this->assertStringContainsString('VARIANT 2 of 2', $second['data']['messages'][0]['content']);
        $this->assertStringContainsString('Variant 1 already has:', $second['data']['messages'][0]['content']);
        $this->assertStringContainsString('idea mcq 3', $second['data']['messages'][0]['content']);
    }

    public function test_the_answer_check_is_sent_in_parallel_batches(): void
    {
        $counts = ['mcq' => 12];
        $this->fakeAi(self::outline($counts));
        $set = $this->processingSet($counts);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $checks = $this->kinds('key_check');
        $this->assertCount(3, $checks, '12 questions → batches of 5, 5, 2');
        $sizes = array_map(fn ($c) => count(json_decode($c['data']['messages'][1]['content'], true)['solve']), $checks);
        sort($sizes);
        $this->assertSame([2, 5, 5], $sizes);
    }

    public function test_progress_is_returned_while_a_set_is_made(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create([
            'user_id' => $teacher->id, 'title' => 'X', 'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_PROCESSING,
            'num_mcq' => 20, 'num_open' => 0, 'credits_spent' => 0,
            'progress' => ['stage' => 'write', 'done' => 12, 'total' => 20],
        ]);

        $this->actingAs($teacher, 'sanctum')->getJson("/api/question-sets/{$set->id}")
            ->assertOk()->assertJsonPath('progress', ['stage' => 'write', 'done' => 12, 'total' => 20]);
        $this->actingAs($teacher, 'sanctum')->getJson('/api/question-sets')
            ->assertOk()->assertJsonPath('0.progress.done', 12);
    }
}
