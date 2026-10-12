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
 * The school's sector: in the Russian or English sector Azərbaycan dili is
 * taught as the state language, an easier programme still in Azerbaijani.
 */
class StateLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sector_is_validated_and_kept_in_the_blueprint(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);
        $body = ['title' => 'İsim', 'language' => 'Azerbaijani', 'subject' => 'Azərbaycan dili', 'grade' => '5', 'counts' => ['mcq' => 2]];

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', $body + ['sector' => 'de'])
            ->assertUnprocessable()->assertJsonValidationErrors('sector');
        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', $body + ['sector' => 'ru'])->assertCreated();

        $this->assertSame('ru', QuestionSet::firstOrFail()->blueprint['sector']);
    }

    public function test_the_state_language_rule_is_only_for_azerbaijani_in_the_russian_or_english_sector(): void
    {
        $this->assertStringContainsString('state (second) language in the Russian sector', OpenRouterService::stateLanguageRule(['subject' => 'Azərbaycan dili', 'sector' => 'ru']));
        $this->assertStringContainsString('English sector', OpenRouterService::stateLanguageRule(['subject' => 'Азербайджанский язык', 'sector' => 'en']));
        // Literature in the Russian sector is Russian literature, not a state-language course.
        $this->assertSame('', OpenRouterService::stateLanguageRule(['subject' => 'Ədəbiyyat', 'sector' => 'ru']));
        $this->assertSame('', OpenRouterService::stateLanguageRule(['subject' => 'Azərbaycan dili', 'sector' => 'az']));
        $this->assertSame('', OpenRouterService::stateLanguageRule(['subject' => 'Azərbaycan dili']));
        $this->assertSame('', OpenRouterService::stateLanguageRule(['subject' => 'Fizika', 'sector' => 'ru']));
    }

    public function test_generation_prompt_carries_the_rule(): void
    {
        $this->fakeOpenRouter();
        GenerateExamJob::dispatchSync($this->makeSet('Azərbaycan dili', 'ru')->id, 'Azerbaijani');
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'STATE LANGUAGE'));
    }

    public function test_no_rule_for_the_native_programme_or_other_subjects(): void
    {
        $this->fakeOpenRouter();
        GenerateExamJob::dispatchSync($this->makeSet('Azərbaycan dili', 'az')->id, 'Azerbaijani');
        GenerateExamJob::dispatchSync($this->makeSet('Fizika', 'ru')->id, 'Russian');
        GenerateExamJob::dispatchSync($this->makeSet('Azərbaycan dili', null)->id, 'Azerbaijani');

        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Assessment context'));
        Http::assertNotSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'STATE LANGUAGE'));
    }

    private function makeSet(string $subject, ?string $sector): QuestionSet
    {
        $teacher = User::factory()->create();

        return QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'İsim',
            'subject' => $subject,
            'grade' => 5,
            'blueprint' => array_filter(['counts' => ['mcq' => 1], 'sector' => $sector]),
            'language' => 'Azerbaijani',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'processing',
            'credits_spent' => 1,
        ]);
    }

    private function fakeOpenRouter(): void
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api']);
        $inner = json_encode([
            'language' => 'Azerbaijani',
            'questions' => [[
                'type' => 'mcq', 'prompt' => 'Hansı sözdür isim?', 'passage' => '', 'options' => ['kitab', 'qaçmaq'],
                'pairs' => [], 'answer' => 'kitab', 'accept' => [], 'explanation' => '', 'bloom' => 'remember',
                'difficulty' => 'easy', 'standard' => '5.1.1', 'skill' => 'nitq hissələri', 'minutes' => 1, 'points' => 1,
            ]],
        ]);
        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);
    }
}
