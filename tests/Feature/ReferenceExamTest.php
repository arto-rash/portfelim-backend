<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Make it like my test X, but…": a teacher's own finished tests as the
 * model for a new one — owned and finished only, carried to the prompt as
 * something to imitate (never a picture file to keep), and kept small.
 */
class ReferenceExamTest extends TestCase
{
    use RefreshDatabase;

    private const PICTURE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg';

    private function set(User $owner, array $attrs = []): QuestionSet
    {
        return QuestionSet::create($attrs + [
            'user_id' => $owner->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Kəsrlər — 6-cı sinif',
            'subject' => 'Riyaziyyat',
            'grade' => '6',
            'blueprint' => ['counts' => ['mcq' => 1]],
            'language' => 'Azerbaijani',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => QuestionSet::STATUS_COMPLETED,
            'credits_spent' => 1,
        ]);
    }

    private function store(User $teacher, array $ids)
    {
        return $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Kəsrlər',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 2],
            'reference_set_ids' => $ids,
        ]);
    }

    public function test_only_the_teachers_own_finished_tests_can_be_a_reference(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);
        $mine = $this->set($teacher);
        $theirs = $this->set(User::factory()->create());
        $unfinished = $this->set($teacher, ['status' => QuestionSet::STATUS_PROCESSING]);

        $this->store($teacher, [$theirs->id])->assertUnprocessable()->assertJsonValidationErrors('reference_set_ids.0');
        $this->store($teacher, [$unfinished->id])->assertUnprocessable()->assertJsonValidationErrors('reference_set_ids.0');
        $this->store($teacher, [$mine->id, $mine->id, $mine->id, $mine->id])->assertUnprocessable()->assertJsonValidationErrors('reference_set_ids');

        $this->store($teacher, [$mine->id])->assertCreated();
        $new = QuestionSet::where('title', 'Kəsrlər')->sole();
        $this->assertSame([$mine->id], $new->blueprint['reference_set_ids']);
        // Pricing is the new test's own count, as always.
        $this->assertSame(2, $new->credits_spent);
    }

    public function test_the_reference_reaches_the_prompt_without_its_picture_files(): void
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api', 'exemplars.enabled' => false]);
        $teacher = User::factory()->create();
        $ref = $this->set($teacher);
        $ref->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => 'Şəkildə kəsrin hansı hissəsi rənglənib? [[pic:'.self::PICTURE.'|280]]',
            'options' => ['1/2', '1/3', '1/4', '2/3'], 'answer' => '1/4', 'explanation' => 'Dörd hissədən biri.', 'points' => 1,
            'figure' => ['kind' => 'image', 'file' => self::PICTURE, 'alt' => 'Dörd hissəyə bölünmüş dairə'],
        ]);
        $ref->questions()->create([
            'type' => 'open', 'position' => 2, 'prompt' => 'Diaqramda 0 və 5 göstərilib.', 'options' => [], 'answer' => '5', 'points' => 1,
            'figure' => ['kind' => 'chart', 'chart' => 'bar', 'categories' => ['A', 'B'], 'series' => [['values' => [0, 5]]]],
        ]);
        $new = $this->set($teacher, ['title' => '7-ci sinif', 'status' => QuestionSet::STATUS_PROCESSING, 'blueprint' => ['counts' => ['mcq' => 1], 'reference_set_ids' => [$ref->id]]]);
        $this->fakeOpenRouter();

        GenerateExamJob::dispatchSync($new->id, 'Azerbaijani');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $user = json_encode($request->data()['messages'][1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return str_contains($body, 'REFERENCE EXAM(S)')
                && str_contains($body, 'REFERENCE EXAM – «Kəsrlər — 6-cı sinif»')
                && str_contains($body, 'kəsrin hansı hissəsi rənglənib? [picture]')
                && str_contains($body, 'Dörd hissəyə bölünmüş dairə')
                // A 0 in a chart is data, not an empty setting.
                && str_contains($body, '\"values\":[0,5]')
                && str_contains($body, 'the REFERENCE EXAM below is the model')
                && ! str_contains($body, self::PICTURE)
                && ! str_contains($user, 'keep ')
                && ! str_contains($user, 'political');
        });
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $new->fresh()->status);
    }

    public function test_someone_elses_test_never_reaches_the_job(): void
    {
        $teacher = User::factory()->create();
        $theirs = $this->set(User::factory()->create());
        $theirs->questions()->create(['type' => 'open', 'position' => 1, 'prompt' => 'Gizli sual', 'options' => [], 'answer' => 'x', 'points' => 1]);
        $new = $this->set($teacher, ['status' => QuestionSet::STATUS_PROCESSING, 'blueprint' => ['counts' => ['mcq' => 1], 'reference_set_ids' => [$theirs->id]]]);
        $specs = [];
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->andReturnUsing(function ($docs, $spec) use (&$specs) {
            $specs[] = $spec;

            return ['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', 'A')]];
        });

        (new GenerateExamJob($new->id, 'Azerbaijani'))->handle($ai);

        $this->assertSame([], $specs[0]['reference']);
    }

    public function test_the_reference_travels_with_the_top_up_and_stays_within_its_budget(): void
    {
        config(['exemplars.enabled' => false]);
        $teacher = User::factory()->create();
        $ref = $this->set($teacher);
        for ($i = 1; $i <= 60; $i++) {
            $ref->questions()->create([
                'type' => 'mcq', 'position' => $i, 'prompt' => "Sual {$i}: ".str_repeat('uzun mətn ', 80),
                'options' => ['a', 'b', 'c', 'd'], 'answer' => 'a', 'explanation' => str_repeat('izah ', 100), 'points' => 1,
            ]);
        }
        $new = $this->set($teacher, ['status' => QuestionSet::STATUS_PROCESSING, 'blueprint' => ['counts' => ['mcq' => 2], 'reference_set_ids' => [$ref->id]]]);
        $specs = [];
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('generateQuestions')->twice()->andReturnUsing(function ($docs, $spec) use (&$specs) {
            $specs[] = $spec;

            return ['model' => 'm', 'language' => 'Azerbaijani', 'questions' => [$this->q('mcq', count($specs) === 1 ? 'A' : 'B')]];
        });

        (new GenerateExamJob($new->id, 'Azerbaijani'))->handle($ai);

        $reference = $specs[0]['reference'][0];
        $this->assertSame(['mcq' => 60], $reference['counts']);
        // Later questions go first; what stays is the start of the test, trimmed.
        $this->assertLessThan(60, count($reference['questions']));
        $this->assertStringStartsWith('Sual 1:', $reference['questions'][0]['prompt']);
        $this->assertLessThanOrEqual(12000, mb_strlen(json_encode($reference['questions'], JSON_UNESCAPED_UNICODE)));
        $this->assertLessThanOrEqual(701, mb_strlen($reference['questions'][0]['prompt']));
        $this->assertSame($specs[0]['reference'], $specs[1]['reference']);
    }

    private function q(string $type, string $prompt): array
    {
        return [
            'type' => $type, 'prompt' => $prompt, 'passage' => null, 'explanation' => null, 'meta' => null, 'points' => 1,
            'options' => ["{$prompt} a", "{$prompt} b", "{$prompt} c", "{$prompt} d"], 'answer' => "{$prompt} a",
        ];
    }

    private function fakeOpenRouter(): void
    {
        $inner = json_encode([
            'language' => 'Azerbaijani',
            'questions' => [[
                'type' => 'mcq', 'prompt' => 'Hansı kəsr böyükdür?', 'passage' => '', 'options' => ['1/2', '1/3', '1/4', '1/5'],
                'pairs' => [], 'answer' => '1/2', 'accept' => [], 'explanation' => '', 'bloom' => 'apply',
                'difficulty' => 'easy', 'standard' => '', 'skill' => 'müqayisə', 'minutes' => 1, 'points' => 1,
            ]],
        ]);
        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);
    }
}
