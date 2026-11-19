<?php

namespace Tests\Feature;

use App\Services\OpenRouterService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Which model each AI job goes to, and the automatic fallback (2026-11-19 switch). */
class ModelRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.ai/api/v1',
            'services.openrouter.model' => 'openai/gpt-6-luna',
            'services.openrouter.check_model' => 'google/gemini-3.5-flash-lite',
            'services.openrouter.fallback_model' => 'google/gemini-3.6-flash',
        ]);
    }

    /**
     * The bodies as they leave, after the middleware: Http::fake's own record
     * is taken before it, so the stub callback is where the change shows.
     *
     * @return list<array<string, mixed>>
     */
    private function sentBodies(callable $send): array
    {
        $bodies = [];
        Http::fake(function (ClientRequest $r) use (&$bodies) {
            $bodies[] = json_decode($r->body(), true);

            return Http::response(['choices' => [['message' => ['content' => '{}']]]]);
        });
        $send();

        return $bodies;
    }

    public function test_every_openrouter_call_names_the_fallback_model(): void
    {
        $sent = $this->sentBodies(fn () => Http::post('https://openrouter.ai/api/v1/chat/completions', ['model' => 'openai/gpt-6-luna', 'messages' => []]));

        $this->assertSame(['openai/gpt-6-luna', 'google/gemini-3.6-flash'], $sent[0]['models']);
        $this->assertSame('openai/gpt-6-luna', $sent[0]['model']);
    }

    public function test_other_hosts_and_the_fallback_itself_are_left_alone(): void
    {
        $sent = $this->sentBodies(function () {
            Http::post('https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', ['model' => 'gemini-3.1-flash-lite']);
            Http::post('https://openrouter.ai/api/v1/chat/completions', ['model' => 'google/gemini-3.6-flash']);
        });

        $this->assertCount(2, $sent);
        $this->assertArrayNotHasKey('models', $sent[0]);
        $this->assertArrayNotHasKey('models', $sent[1]);
    }

    public function test_no_fallback_when_none_is_set(): void
    {
        config(['services.openrouter.fallback_model' => '']);
        $sent = $this->sentBodies(fn () => Http::post('https://openrouter.ai/api/v1/chat/completions', ['model' => 'openai/gpt-6-luna']));

        $this->assertArrayNotHasKey('models', $sent[0]);
    }

    public function test_the_answer_recheck_goes_to_the_check_model(): void
    {
        $payload = (new \ReflectionMethod(OpenRouterService::class, 'reviewPayload'))
            ->invoke(app(OpenRouterService::class), ...$this->reviewArgs());

        $this->assertSame('google/gemini-3.5-flash-lite', $payload['model']);
    }

    public function test_writing_a_test_thinks_at_the_configured_level(): void
    {
        $with = new \ReflectionMethod(OpenRouterService::class, 'withExamReasoning');
        $ai = app(OpenRouterService::class);

        config(['services.openrouter.exam_reasoning' => 'low']);
        $this->assertSame(['effort' => 'low', 'exclude' => true], $with->invoke($ai, ['model' => 'm'])['reasoning']);

        // A payload that already says how to think keeps it; null leaves the model's default.
        $this->assertSame(['effort' => 'high'], $with->invoke($ai, ['reasoning' => ['effort' => 'high']])['reasoning']);
        config(['services.openrouter.exam_reasoning' => null]);
        $this->assertArrayNotHasKey('reasoning', $with->invoke($ai, ['model' => 'm']));
    }

    /** @return list<mixed> */
    private function reviewArgs(): array
    {
        $params = (new \ReflectionMethod(OpenRouterService::class, 'reviewPayload'))->getParameters();

        return array_map(fn (\ReflectionParameter $p) => match ((string) $p->getType()) {
            'array' => [['id' => 0, 'type' => 'mcq', 'prompt' => '2+2?', 'options' => ['3', '4'], 'answer' => '4']],
            'string' => 'Azerbaijani',
            'int' => 0,
            'bool' => false,
            default => $p->isDefaultValueAvailable() ? $p->getDefaultValue() : null,
        }, $params);
    }
}
