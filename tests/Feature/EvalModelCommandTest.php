<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EvalModelCommandTest extends TestCase
{
    public function test_scores_benchmark_rows_against_the_model(): void
    {
        config([
            'services.openrouter.key' => 'test',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://or.example/api',
        ]);

        Http::fake([
            'datasets-server.huggingface.co/*' => Http::response([
                'rows' => [
                    ['row' => ['question' => 'Sürət nədir?', 'answer' => 'A', 'subject' => 'Physics', 'choices' => ['a', 'b', 'c', 'd'], 'CoT' => '']],
                    ['row' => ['question' => 'Kök nədir?', 'answer' => 'B', 'subject' => 'Biology', 'choices' => ['a', 'b', 'c', 'd'], 'CoT' => '']],
                ],
                'num_rows_total' => 2,
            ], 200),
            'or.example/*' => Http::response(['choices' => [['message' => ['content' => '{"answer":"A"}']]]], 200),
        ]);

        // Model always answers "A": correct on row 1 (gold A), wrong on row 2 (gold B).
        $this->artisan('eval:model', ['--limit' => 2])->assertExitCode(0);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'or.example/api/chat/completions'));
    }
}
