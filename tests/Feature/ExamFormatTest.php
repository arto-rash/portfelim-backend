<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Jobs\RefineExamJob;
use App\Models\CurriculumBook;
use App\Models\ExemplarQuestion;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Standardized exams picked in the Fənn dropdown (config/exams.php): the slug
 * is validated and stored, its format reaches the prompt in place of a
 * curriculum, textbook grounding is skipped, and Azerbaijani exam exemplars
 * ride along only for the Azerbaijani exams.
 */
class ExamFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_validates_and_keeps_the_exam(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Reading',
            'language' => 'English',
            'counts' => ['mcq' => 4],
            'exam' => 'no-such-exam',
        ])->assertUnprocessable()->assertJsonValidationErrors('exam');

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Reading',
            'language' => 'English',
            'counts' => ['mcq' => 4],
            'exam' => 'ielts',
            // An exam brings its own format: a curriculum sent alongside is dropped.
            'curriculum' => 'Azerbaijani national curriculum',
        ])->assertCreated();

        $set = QuestionSet::firstOrFail();
        $this->assertSame('ielts', $set->exam);
        $this->assertNull($set->curriculum);
    }

    public function test_every_exam_has_a_name_and_a_format(): void
    {
        foreach (config('exams') as $slug => $exam) {
            $this->assertNotEmpty($exam['name'], $slug);
            $this->assertNotEmpty($exam['format'], $slug);
            $this->assertIsBool($exam['local'], $slug);
        }
    }

    public function test_an_international_exam_gets_its_format_and_no_exemplars_or_grounding(): void
    {
        $this->seedExemplarAndBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['exam' => 'ielts', 'subject' => 'İngilis dili', 'grade' => '8', 'curriculum' => 'Azerbaijani national curriculum']);

        GenerateExamJob::dispatchSync($set->id, 'English');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'EXAM FORMAT')
                && str_contains($body, 'IELTS Academic')
                && str_contains($body, 'Not Given')
                && ! str_contains($body, 'Curriculum: ')
                && ! str_contains($body, 'STYLE EXEMPLARS')
                && ! str_contains($body, 'OFFICIAL CURRICULUM TOPIC LIST');
        });
    }

    public function test_an_azerbaijani_exam_keeps_exemplars_and_asks_for_five_options(): void
    {
        $this->seedExemplarAndBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['exam' => 'buraxilis-11', 'subject' => 'İngilis dili']);

        GenerateExamJob::dispatchSync($set->id, 'English');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'EXAM FORMAT')
                && str_contains($body, 'Buraxılış')
                && str_contains($body, 'exactly 5 plausible options')
                && str_contains($body, 'STYLE EXEMPLARS');
        });
    }

    public function test_an_old_free_text_curriculum_still_reaches_the_prompt(): void
    {
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['curriculum' => 'SAT', 'subject' => 'Riyaziyyat']);

        GenerateExamJob::dispatchSync($set->id, 'English');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'Curriculum: SAT')
                && ! str_contains($body, 'EXAM FORMAT')
                && str_contains($body, 'exactly 4 plausible options');
        });
    }

    public function test_refine_keeps_the_exam_context(): void
    {
        $set = $this->makeProcessingSet(['exam' => 'sat-math', 'subject' => null]);
        $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => 'Original', 'options' => ['1', '2', '3', '4'],
            'answer' => '1', 'explanation' => '', 'points' => 1,
        ]);
        $this->fakeOpenRouter();

        RefineExamJob::dispatchSync($set->id, 'Make it harder', 1);

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'Make it harder')
                && str_contains($body, 'Digital SAT – Math')
                && str_contains($body, 'student-produced');
        });
    }

    public function test_answers_are_dealt_over_five_letters_when_questions_have_five_choices(): void
    {
        $questions = [];
        for ($i = 0; $i < 10; $i++) {
            $questions[] = ['type' => 'mcq', 'options' => ['a', 'b', 'c', 'd', 'e'], 'answer' => 'a'];
        }

        $positions = array_map(
            fn ($q) => array_search('a', $q['options'], true),
            OpenRouterService::dealAnswerPositions($questions),
        );

        // Two whole rounds of A–E: every letter, E included, exactly twice.
        $counts = array_count_values($positions);
        ksort($counts);
        $this->assertSame([0 => 2, 1 => 2, 2 => 2, 3 => 2, 4 => 2], $counts);
    }

    public function test_fixed_choice_sets_keep_their_printed_order(): void
    {
        $dealt = OpenRouterService::dealAnswerPositions([
            ['type' => 'mcq', 'options' => ['Not Given', 'No', 'Yes'], 'answer' => 'Yes'],
            ['type' => 'mcq', 'options' => ['False.', 'True.', 'Not given.'], 'answer' => 'True.'],
        ]);

        $this->assertSame(['Yes', 'No', 'Not Given'], $dealt[0]['options']);
        $this->assertSame(['True.', 'False.', 'Not given.'], $dealt[1]['options']);
    }

    private function seedExemplarAndBook(): void
    {
        ExemplarQuestion::insert([[
            'source' => 'test', 'subject_key' => 'english', 'grade' => null, 'type' => 'mcq',
            'prompt' => 'Choose the correct article for "apple".', 'options' => json_encode(['a', 'an', 'the']),
            'answer' => 'an', 'topic' => 'Articles', 'created_at' => now(), 'updated_at' => now(),
        ]]);
        CurriculumBook::create([
            'source_id' => '1', 'curriculum' => 'Azerbaijani national curriculum', 'subject_key' => 'english',
            'grade' => 8, 'title' => 'English - 8', 'topics' => ['1.1. Articles'], 'ingested_at' => now(),
        ]);
    }

    private function makeProcessingSet(array $attrs): QuestionSet
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api']);
        $teacher = User::factory()->create();

        return QuestionSet::create($attrs + [
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Articles',
            'blueprint' => ['counts' => ['mcq' => 1]],
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'processing',
            'credits_spent' => 1,
        ]);
    }

    private function fakeOpenRouter(): void
    {
        $inner = json_encode([
            'language' => 'English',
            'questions' => [[
                'type' => 'mcq', 'prompt' => 'Pick one', 'passage' => '', 'options' => ['a', 'an', 'the', 'no article'],
                'pairs' => [], 'answer' => 'an', 'accept' => [], 'explanation' => '', 'bloom' => 'apply',
                'difficulty' => 'easy', 'standard' => '', 'skill' => 'grammar', 'minutes' => 1, 'points' => 1,
            ]],
        ]);
        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);
    }
}
