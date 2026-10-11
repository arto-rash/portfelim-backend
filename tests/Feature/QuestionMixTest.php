<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The teacher's instructions decide the question mix when they set one, and
 * the generated exam is held to that mix.
 */
class QuestionMixTest extends TestCase
{
    use RefreshDatabase;

    private const FORM_MIX = ['mcq' => 4, 'true_false' => 2, 'fill_blank' => 2, 'matching' => 1, 'ordering' => 1, 'open' => 2];

    private const TURAL = 'Ümumi 25 sual olacaq. 15 qapalı, 6 açıq, 4 ətraflı sual olsun. Boşluğu doldur kimi suallar olmasın. '
        .'Uyğunlaşdırma olmasın. Sıralama olmasın.';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
    }

    /** The mix call answers with $answer (an array, or raw text); nothing else is expected. */
    private function fakeMix(array|string $answer, int $status = 200): void
    {
        Http::fake(['*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => is_string($answer) ? $answer : json_encode($answer)]]],
        ], $status)]);
    }

    private function mix(bool $overrides, array $counts, string $reason = 'ok'): array
    {
        return ['overrides' => $overrides, 'counts' => array_merge(array_fill_keys(['mcq', 'open', 'true_false', 'fill_blank', 'matching', 'ordering'], 0), $counts), 'reason' => $reason];
    }

    private function store(User $teacher, ?string $instructions, int $variants = 1): void
    {
        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', array_filter([
            'title' => 'Sınaq',
            'language' => 'Azerbaijani',
            'subject' => 'Riyaziyyat',
            'grade' => '9',
            'counts' => self::FORM_MIX,
            'instructions' => $instructions,
            'num_variants' => $variants,
        ]))->assertCreated();
    }

    public function test_turals_brief_sets_the_mix_and_total_for_every_variant(): void
    {
        Queue::fake();
        $this->fakeMix($this->mix(true, ['mcq' => 15, 'open' => 10]));
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, self::TURAL, variants: 2);

        $sets = QuestionSet::orderBy('variant_number')->get();
        $this->assertCount(2, $sets);
        foreach ($sets as $set) {
            $this->assertSame(['mcq' => 15, 'open' => 10], $set->blueprint['counts']);
            $this->assertSame('instructions', $set->blueprint['counts_source']);
            $this->assertSame(self::FORM_MIX, $set->blueprint['requested_counts']);
            $this->assertSame([15, 10], [$set->num_mcq, $set->num_open]);
            $this->assertSame(25, $set->credits_spent);
        }
        // Read once for the whole exam, not once per variant.
        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $user = json_decode($r->data()['messages'][1]['content'], true);

            return $r->data()['response_format']['json_schema']['name'] === 'question_mix'
                && $user['instructions'] === self::TURAL
                && $user['requested_total'] === 12;
        });
    }

    public function test_all_multiple_choice(): void
    {
        Queue::fake();
        $this->fakeMix($this->mix(true, ['mcq' => 12]));
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, 'Bütün suallar 4 variantlı test sualı olsun.');

        $this->assertSame(['mcq' => 12], QuestionSet::sole()->blueprint['counts']);
    }

    public function test_instructions_that_dont_touch_the_mix_keep_the_form_mix(): void
    {
        Queue::fake();
        $this->fakeMix($this->mix(false, self::FORM_MIX));
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, 'Kvadrat tənliklər mövzusundan, çətin olsun.');

        $set = QuestionSet::sole();
        $this->assertSame(self::FORM_MIX, $set->blueprint['counts']);
        $this->assertArrayNotHasKey('counts_source', $set->blueprint);
    }

    public function test_no_instructions_no_call(): void
    {
        Queue::fake();
        Http::fake();
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, null);

        Http::assertNothingSent();
        $this->assertSame(self::FORM_MIX, QuestionSet::sole()->blueprint['counts']);
    }

    /** @return array<string, array{0: array|string, 1?: int}> */
    public static function unusableAnswers(): array
    {
        $zeros = ['mcq' => 0, 'open' => 0, 'true_false' => 0, 'fill_blank' => 0, 'matching' => 0, 'ordering' => 0];

        return [
            'server error' => [[], 500],
            'not json' => ['Sorry, I cannot help with that.'],
            'all zero' => [['overrides' => true, 'counts' => $zeros, 'reason' => '']],
            'over the limit' => [['overrides' => true, 'counts' => ['mcq' => 40, 'open' => 20] + $zeros, 'reason' => '']],
            'negative' => [['overrides' => true, 'counts' => ['mcq' => -3, 'open' => 10] + $zeros, 'reason' => '']],
            'fraction' => [['overrides' => true, 'counts' => ['mcq' => 2.5, 'open' => 10] + $zeros, 'reason' => '']],
            'unknown type' => [['overrides' => true, 'counts' => ['essay' => 5] + $zeros, 'reason' => '']],
            'no counts' => [['overrides' => true, 'reason' => '']],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_answer_keeps_the_form_mix(array|string $answer, int $status = 200): void
    {
        Queue::fake();
        $this->fakeMix($answer, $status);
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, self::TURAL);

        $this->assertSame(self::FORM_MIX, QuestionSet::sole()->blueprint['counts']);
    }

    public function test_a_timeout_keeps_the_form_mix(): void
    {
        Queue::fake();
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $teacher = User::factory()->create(['credits' => 100]);

        $this->store($teacher, self::TURAL);

        $this->assertSame(self::FORM_MIX, QuestionSet::sole()->blueprint['counts']);
    }

    // ---- the job holds the exam to the mix ----

    private function processingSet(array $counts): QuestionSet
    {
        return QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Köklər', 'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_PROCESSING, 'num_mcq' => $counts['mcq'] ?? 0, 'num_open' => $counts['open'] ?? 0,
            'blueprint' => ['counts' => $counts], 'credits_spent' => 0,
        ]);
    }

    private function q(string $type, string $prompt): array
    {
        return [
            'type' => $type, 'prompt' => $prompt, 'passage' => null, 'explanation' => null, 'meta' => null, 'points' => 1,
            'options' => $type === 'mcq' ? ["{$prompt} a", "{$prompt} b", "{$prompt} c", "{$prompt} d"] : [],
            'answer' => $type === 'mcq' ? "{$prompt} a" : 'model answer',
        ];
    }

    public function test_a_shortfall_is_topped_up_and_extras_are_trimmed(): void
    {
        $set = $this->processingSet(['mcq' => 3, 'open' => 1]);
        $specs = [];
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->twice()->andReturnUsing(function ($docs, $spec) use (&$specs) {
            $specs[] = $spec;

            return count($specs) === 1
                // 2 of 3 mcq, 2 open where 1 was asked, and a true/false nobody asked for.
                ? ['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', 'A'), $this->q('open', 'B'), $this->q('true_false', 'C'), $this->q('mcq', 'D'), $this->q('open', 'E')]]
                : ['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', 'F'), $this->q('mcq', 'G')]];
        });

        (new GenerateExamJob($set->id, 'Azerbaijani'))->handle($ai);

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(['A', 'B', 'D', 'F'], $set->questions()->orderBy('position')->pluck('prompt')->all());
        $this->assertSame(['mcq' => 1], $specs[1]['counts']);
        $this->assertSame(['A', 'B', 'D'], $specs[1]['avoid_prompts']);
        $this->assertFalse($specs[1]['use_passage']);
        $this->assertSame([3, 1], [$set->num_mcq, $set->num_open]);
        $this->assertSame(['mcq' => 3, 'open' => 1], $set->blueprint['produced_counts']);
        foreach ($set->questions()->where('type', 'mcq')->get() as $q) {
            $this->assertContains($q->answer, $q->options);
        }
    }

    public function test_a_failed_top_up_keeps_the_exam_with_what_there_is(): void
    {
        $set = $this->processingSet(['mcq' => 3]);
        $calls = 0;
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 2) {
                throw new RuntimeException('model down');
            }

            return ['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', 'A'), $this->q('mcq', 'B')]];
        });

        (new GenerateExamJob($set->id, 'Azerbaijani'))->handle($ai);

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(2, $set->questions()->count());
        $this->assertSame(2, $set->num_mcq);
    }

    public function test_an_exact_mix_makes_no_second_call(): void
    {
        $set = $this->processingSet(['mcq' => 2]);
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->once()
            ->andReturn(['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', 'A'), $this->q('mcq', 'B')]]);

        (new GenerateExamJob($set->id, 'Azerbaijani'))->handle($ai);

        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->refresh()->status);
    }

    public function test_no_usable_questions_fails_the_exam(): void
    {
        $set = $this->processingSet(['mcq' => 2]);
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->twice()
            ->andReturn(['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('open', 'X')]]);

        (new GenerateExamJob($set->id, 'Azerbaijani'))->handle($ai);

        $this->assertSame(QuestionSet::STATUS_FAILED, $set->refresh()->status);
    }

    public function test_the_prompt_puts_the_instructions_first(): void
    {
        Http::fake(['*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [
            ['type' => 'mcq', 'prompt' => 'Q', 'passage' => '', 'options' => ['a', 'b'], 'pairs' => [], 'answer' => 'a', 'accept' => [], 'explanation' => '', 'bloom' => 'apply', 'difficulty' => 'easy', 'skill' => '', 'points' => 1],
        ]])]]]])]);

        app(OpenRouterService::class)->generateQuestions(collect(), ['counts' => ['mcq' => 1], 'instructions' => 'Hamısı çətin olsun.', 'avoid_prompts' => ['Old one']]);

        Http::assertSent(function (Request $r) {
            $system = $r->data()['messages'][0]['content'];
            $user = $r->data()['messages'][1]['content'][0]['text'];

            return str_contains($system, "The teacher's instructions (in the user message) are authoritative")
                && str_contains($user, "Teacher's instructions (these take priority over everything else):\nHamısı çətin olsun.")
                && str_contains($user, '- Old one');
        });
    }

    public function test_the_list_counts_every_type_a_set_has(): void
    {
        $teacher = User::factory()->create();
        $made = QuestionSet::create([
            'user_id' => $teacher->id, 'variant_number' => 1, 'title' => 'Mixed', 'language' => 'Azerbaijani',
            'num_mcq' => 2, 'num_open' => 1, 'status' => QuestionSet::STATUS_COMPLETED, 'credits_spent' => 1,
        ]);
        foreach (['mcq', 'true_false', 'mcq', 'open', 'true_false', 'fill_blank'] as $i => $type) {
            $made->questions()->create(['type' => $type, 'position' => $i + 1, 'prompt' => "Q{$i}", 'options' => [], 'answer' => 'a', 'points' => 1]);
        }
        // Still being made: what was asked for.
        $making = QuestionSet::create([
            'user_id' => $teacher->id, 'variant_number' => 1, 'title' => 'Making', 'language' => 'Azerbaijani',
            'blueprint' => ['counts' => ['open' => 3, 'mcq' => 2]],
            'num_mcq' => 2, 'num_open' => 3, 'status' => QuestionSet::STATUS_PROCESSING, 'credits_spent' => 1,
        ]);

        $list = collect($this->actingAs($teacher, 'sanctum')->getJson('/api/question-sets')->assertOk()->json())->keyBy('id');

        $this->assertSame(['mcq' => 2, 'open' => 1, 'true_false' => 2, 'fill_blank' => 1], $list[$made->id]['type_counts']);
        $this->assertSame(6, $list[$made->id]['questions_count']);
        $this->assertSame(['mcq' => 2, 'open' => 3], $list[$making->id]['type_counts']);
    }
}
