<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\ExemplarQuestion;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExemplarBank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExemplarBankTest extends TestCase
{
    use RefreshDatabase;

    private function seedExemplars(): void
    {
        ExemplarQuestion::insert([
            [
                'source' => 'test', 'subject_key' => 'math', 'grade' => null, 'type' => 'mcq',
                'prompt' => 'Kvadrat kökün qiyməti nədir?', 'options' => json_encode(['5', '6', '7'], JSON_UNESCAPED_UNICODE),
                'answer' => '5', 'topic' => 'Kvadrat kök', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source' => 'test', 'subject_key' => 'math', 'grade' => null, 'type' => 'open',
                'prompt' => 'Kvadrat kökü tərif edin.', 'options' => null,
                'answer' => 'Ədədin kvadratı verilmiş ədədə bərabər olan ədəd', 'topic' => 'Kvadrat kök', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source' => 'test', 'subject_key' => 'english', 'grade' => null, 'type' => 'mcq',
                'prompt' => 'Choose the correct article for "apple".', 'options' => json_encode(['a', 'an', 'the'], JSON_UNESCAPED_UNICODE),
                'answer' => 'an', 'topic' => 'Elementary english', 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
    }

    public function test_subject_key_mapping(): void
    {
        $bank = app(ExemplarBank::class);
        $this->assertSame('math', $bank->subjectKeyFor('Riyaziyyat'));
        $this->assertSame('physics', $bank->subjectKeyFor('Fizika'));
        $this->assertSame('math', $bank->subjectKeyFor('subj_math'));
        $this->assertNull($bank->subjectKeyFor('Astronomiya'));
        $this->assertNull($bank->subjectKeyFor(null));
    }

    public function test_classifier_infers_subject_from_chapter_text(): void
    {
        $bank = app(ExemplarBank::class);
        $this->assertSame('physics', $bank->classify('Hərəkət və qüvvələr'));
        $this->assertSame('biology', $bank->classify('Zoologiya'));
        $this->assertSame('english', $bank->classify('Elementary english'));
        $this->assertSame('history', $bank->classify('Azərbaycan xanlıqları'));
        // "Kvadrat kök" must resolve to math, not biology (bare "kök" = plant root).
        $this->assertSame('math', $bank->classify('Kvadrat kök'));
        $this->assertNull($bank->classify('Bölmə')); // deliberately ambiguous → unclassified
    }

    public function test_examples_are_filtered_by_subject_and_ranked_by_topic(): void
    {
        $this->seedExemplars();
        $bank = app(ExemplarBank::class);

        $math = $bank->examplesFor('math', null, 'Kvadrat köklər', ['mcq'], 3);
        $this->assertNotEmpty($math);
        $this->assertSame('mcq', $math[0]['type']);
        $this->assertStringContainsString('Kvadrat', $math[0]['prompt']);
        // English exemplar must not leak into a math request.
        foreach ($math as $e) {
            $this->assertStringNotContainsString('article', $e['prompt']);
        }

        // A subject with no exemplars yields nothing.
        $this->assertSame([], $bank->examplesFor('chemistry', null, 'Turşular', ['mcq'], 3));
    }

    public function test_open_requests_get_open_exemplars(): void
    {
        $this->seedExemplars();
        $bank = app(ExemplarBank::class);

        $res = $bank->examplesFor('math', null, 'Kvadrat kök', ['open'], 3);
        $this->assertNotEmpty($res);
        $this->assertSame('open', $res[0]['type']);
    }

    public function test_generation_injects_exemplars(): void
    {
        $this->seedExemplars();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet('Riyaziyyat', 'Kvadrat köklər');

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'STYLE EXEMPLARS')
                && str_contains($body, 'Kvadrat kök'); // the matched exemplar's text
        });
    }

    public function test_generation_omits_exemplars_when_subject_has_none(): void
    {
        $this->seedExemplars();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet('Kimya', 'Turşular və qələvilər');

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data()), 'STYLE EXEMPLARS'));
    }

    private function makeProcessingSet(string $subject, string $title): QuestionSet
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api']);
        $teacher = User::factory()->create();

        return QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => $title,
            'subject' => $subject,
            'grade' => 8,
            'blueprint' => ['counts' => ['mcq' => 1]],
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
