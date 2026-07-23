<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\CurriculumBook;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\CurriculumGrounding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CurriculumGroundingTest extends TestCase
{
    use RefreshDatabase;

    private function seedBook(): CurriculumBook
    {
        $book = CurriculumBook::create([
            'source_id' => '393',
            'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math',
            'grade' => 8,
            'title' => 'Riyaziyyat - 8',
            'topics' => ['1.1. Kvadrat kök', '1.2. Tənliklər', '1.3. Pifaqor teoremi'],
            'ingested_at' => now(),
        ]);
        $book->chapters()->createMany([
            ['section' => '1.1', 'title' => 'Kvadrat kök', 'position' => 1, 'text' => 'Kvadrat kök haqqında dərs. Hesabi kvadrat kök və onun xassələri.'],
            ['section' => '1.2', 'title' => 'Tənliklər', 'position' => 2, 'text' => 'Xətti tənliklərin həlli. Tənlik qurma və köklərin tapılması.'],
            ['section' => '1.3', 'title' => 'Pifaqor teoremi', 'position' => 3, 'text' => 'Düzbucaqlı üçbucaqda Pifaqor teoremi və tətbiqləri.'],
        ]);

        return $book;
    }

    public function test_lookup_reports_available_book_with_topics(): void
    {
        $this->seedBook();
        $g = app(CurriculumGrounding::class);

        $res = $g->lookup('Azerbaijani national curriculum', 'Riyaziyyat', 8);
        $this->assertTrue($res['available']);
        $this->assertSame('Mathematics', $res['subject']);
        $this->assertSame(3, $res['topic_count']);
        $this->assertContains('1.2. Tənliklər', $res['sample_topics']);

        // Wrong grade / unknown subject → not available.
        $this->assertFalse($g->lookup('Azerbaijani national curriculum', 'Riyaziyyat', 9)['available']);
        $this->assertFalse($g->lookup('Azerbaijani national curriculum', 'Astronomiya', 8)['available']);
    }

    public function test_context_always_returns_toc_and_matches_the_topic(): void
    {
        $book = $this->seedBook();
        $g = app(CurriculumGrounding::class);

        $ctx = $g->contextFor($book, 'Tənliklər', null);
        $this->assertCount(3, $ctx['toc']); // full topic list always
        $this->assertNotEmpty($ctx['chapters']);
        $this->assertSame('1.2', $ctx['chapters'][0]['section']); // matched the right chapter

        // No topic → ToC only, no chapters.
        $empty = $g->contextFor($book, '', null);
        $this->assertCount(3, $empty['toc']);
        $this->assertSame([], $empty['chapters']);
    }

    public function test_generation_injects_curriculum_context_when_book_exists(): void
    {
        $this->seedBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['use_curriculum' => true]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'OFFICIAL CURRICULUM TOPIC LIST')
                && str_contains($body, 'CURRICULUM LESSON')
                && str_contains($body, 'Xətti tənlik'); // the matched chapter's lesson text
        });
    }

    public function test_generation_omits_curriculum_when_toggled_off(): void
    {
        $this->seedBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['use_curriculum' => false]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data()), 'OFFICIAL CURRICULUM TOPIC LIST'));
    }

    public function test_lookup_endpoint(): void
    {
        $this->seedBook();
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/curriculum/lookup?subject=Riyaziyyat&grade=8&curriculum='.urlencode('Azerbaijani national curriculum'))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('subject', 'Mathematics');

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/curriculum/lookup?subject=Riyaziyyat&grade=12')
            ->assertOk()
            ->assertJsonPath('available', false);
    }

    public function test_book_selection_matches_requested_language(): void
    {
        CurriculumBook::create([
            'source_id' => '393', 'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math', 'grade' => 8, 'title' => 'Riyaziyyat - 8',
            'topics' => ['1.1. Kvadrat kök'], 'ingested_at' => now()->subDay(),
        ]);
        CurriculumBook::create([
            'source_id' => '394', 'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math', 'grade' => 8, 'title' => 'Математика - 8',
            'topics' => ['1.1. Действительные числа'], 'ingested_at' => now(),
        ]);
        $g = app(CurriculumGrounding::class);
        $c = 'Azerbaijani national curriculum';

        $this->assertSame('Математика - 8', $g->bookFor($c, 'math', 8, 'Russian')->title);
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, 'Azerbaijani')->title);
        // auto / unknown → Azerbaijani edition, even though the Russian one was ingested later.
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, 'auto')->title);
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, null)->title);
    }

    private function makeProcessingSet(array $blueprintExtra): QuestionSet
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api']);
        $teacher = User::factory()->create();

        return QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Tənliklər',
            'subject' => 'Riyaziyyat',
            'grade' => 8,
            'curriculum' => 'Azerbaijani national curriculum',
            'blueprint' => ['counts' => ['mcq' => 1]] + $blueprintExtra,
            'language' => 'Azerbaijani',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'processing',
            'credits_spent' => 1,
        ]);
    }

    private function fakeOpenRouter(): void
    {
        $inner = json_encode([
            'language' => 'Azerbaijani',
            'questions' => [[
                'type' => 'mcq', 'prompt' => '2+2?', 'passage' => '', 'options' => ['3', '4'],
                'pairs' => [], 'answer' => '4', 'accept' => [], 'explanation' => '', 'bloom' => 'apply',
                'difficulty' => 'easy', 'standard' => '8.1.1', 'skill' => 'hesablama', 'minutes' => 1, 'points' => 1,
            ]],
        ]);
        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);
    }
}
