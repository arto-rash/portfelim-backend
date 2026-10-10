<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamRequestInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The new-exam page's one sentence, read into the form's fields.
 */
class ExamInterpretTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'big-model',
            'services.openrouter.interpret_model' => 'small-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
    }

    /** The model's answer: every field empty but what $fields says. */
    private function answer(array $fields = []): array
    {
        $counts = array_merge(array_fill_keys(['mcq', 'true_false', 'fill_blank', 'matching', 'ordering', 'open'], 0), $fields['counts'] ?? []);
        unset($fields['counts']);

        return array_merge([
            'subject' => '', 'exam' => '', 'exam_subject' => '', 'grade' => '', 'topic' => '', 'total' => 0,
            'only' => [], 'difficulty' => '', 'assessment_type' => '', 'language' => '', 'written_in' => '', 'reference' => '',
            'instructions' => '', 'question' => '',
        ], $fields, ['counts' => $counts]);
    }

    private function fake(array|string $answer, int $status = 200): void
    {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => is_string($answer) ? $answer : json_encode($answer)]]],
            'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 120],
        ], $status)]);
    }

    private function interpret(User $teacher, string $text, array $extra = [])
    {
        return $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets/interpret', $extra + ['text' => $text, 'locale' => 'az']);
    }

    private function finished(User $owner, string $title, array $attrs = []): QuestionSet
    {
        $set = QuestionSet::create($attrs + [
            'user_id' => $owner->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1, 'title' => $title,
            'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0, 'status' => QuestionSet::STATUS_COMPLETED, 'credits_spent' => 1,
        ]);
        $set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => '1/2 + 1/2 = ?', 'options' => ['1', '2'], 'answer' => '1', 'points' => 1]);

        return $set;
    }

    public function test_a_sentence_becomes_the_forms_fields(): void
    {
        $this->fake($this->answer([
            'subject' => 'subj_math', 'grade' => '9', 'topic' => 'Kvadratik funksiya', 'total' => 15,
            'counts' => ['open' => 3], 'instructions' => 'qrafikli suallar da olsun', 'written_in' => 'Azerbaijani',
        ]));
        $teacher = User::factory()->create();

        $this->interpret($teacher, '9-cu sinif, kvadratik funksiya, 15 sual, 3-ü açıq, qrafikli suallar da olsun')
            ->assertOk()
            ->assertJson([
                'understood' => true,
                'subject' => 'subj_math',
                'exam' => null,
                'grade' => '9',
                'topic' => 'Kvadratik funksiya',
                'total' => 15,
                // The rest of a stated total goes to test questions.
                'counts' => ['mcq' => 12, 'open' => 3],
                'difficulty' => null,
                'language' => null,
                'sentence_language' => 'Azerbaijani',
                'instructions' => 'qrafikli suallar da olsun',
                'reference_set_ids' => [],
                'needs' => null,
            ]);

        // The small model, a strict schema, no titles of the teacher's tests.
        Http::assertSent(fn (Request $r) => $r['model'] === 'small-model'
            && $r['response_format']['json_schema']['strict'] === true
            && $r['temperature'] === 0);
    }

    public function test_an_exam_takes_the_place_of_subject_and_grade(): void
    {
        $this->fake($this->answer([
            'subject' => 'subj_english', 'exam' => 'buraxilis-11', 'exam_subject' => 'subj_english', 'grade' => '11', 'total' => 30,
        ]));

        $this->interpret(User::factory()->create(), 'Buraxılış imtahanı, ingilis dili, 30 sual')
            ->assertOk()
            ->assertJson(['exam' => 'buraxilis-11', 'exam_subject' => 'subj_english', 'subject' => null, 'grade' => null, 'total' => 30, 'counts' => null, 'needs' => null]);
    }

    public function test_values_outside_the_allowed_ones_are_dropped(): void
    {
        $this->fake($this->answer([
            'subject' => 'subj_astrology', 'exam' => 'bogus', 'grade' => '14', 'topic' => str_repeat('a', 400), 'total' => 999,
            'counts' => ['mcq' => -2, 'open' => 500], 'difficulty' => 'insane', 'assessment_type' => 'homework', 'language' => 'Klingon',
            'question' => 'no question mark',
        ]));

        $response = $this->interpret(User::factory()->create(), 'nəsə')->assertOk()
            ->assertJson([
                'understood' => true, 'subject' => null, 'exam' => null, 'grade' => null, 'total' => 50, 'counts' => null,
                'difficulty' => null, 'language' => null, 'assessment_type' => 'homework', 'purpose' => 'homework',
            ]);
        $this->assertSame(120, mb_strlen($response->json('topic')));
    }

    public function test_hamisi_test_spreads_the_total_over_the_allowed_types(): void
    {
        $this->fake($this->answer(['topic' => 'Kəsrlər', 'total' => 10, 'only' => ['mcq']]));

        $this->interpret(User::factory()->create(), 'Kəsrlər, 10 sual, hamısı test olsun')
            ->assertJson(['total' => 10, 'counts' => ['mcq' => 10]]);
    }

    public function test_nothing_to_write_about_asks_one_question(): void
    {
        $this->fake($this->answer(['question' => 'Hansı mövzu? — məs. Kəsrlər']));

        $this->interpret(User::factory()->create(), 'testi hazırla')
            ->assertOk()
            ->assertJson(['understood' => true, 'topic' => null, 'needs' => 'Hansı mövzu? — məs. Kəsrlər']);
    }

    public function test_the_reference_is_matched_among_the_teachers_own_finished_tests_only(): void
    {
        $teacher = User::factory()->create();
        $other = User::factory()->create();
        $theirs = $this->finished($other, 'Kəsrlər');
        $unfinished = $this->finished($teacher, 'Kəsrlər', ['status' => QuestionSet::STATUS_PROCESSING]);
        $mine = $this->finished($teacher, 'Kəsrlər — 6-cı sinif');
        $this->finished($teacher, 'Kəsrlər — 6-cı sinif (yeni) 2-ci variant');

        // ə/e-insensitive: typed without the Azerbaijani letters.
        $this->fake($this->answer(['grade' => '7', 'reference' => 'Kesrler']));

        $this->interpret($teacher, 'Kesrler testim kimi, amma 7-ci sinif üçün')
            ->assertOk()
            ->assertJson([
                'grade' => '7',
                'reference_set_ids' => [$mine->id],
                'references' => [['id' => $mine->id, 'title' => 'Kəsrlər — 6-cı sinif']],
                // An earlier test is something to write about.
                'needs' => null,
            ]);

        // Someone else's test never matches, nor an unfinished one.
        $this->fake($this->answer(['reference' => 'Kəsrlər']));
        $stranger = User::factory()->create();
        $this->interpret($stranger, 'Kəsrlər testim kimi')->assertJson(['reference_set_ids' => []]);
        $this->assertNotContains($theirs->id, $this->interpret($teacher, 'Kəsrlər testim kimi')->json('reference_set_ids'));
        $this->assertNotContains($unfinished->id, $this->interpret($teacher, 'Kəsrlər testim kimi')->json('reference_set_ids'));
    }

    public function test_a_failed_call_says_so_and_still_matches_the_reference_locally(): void
    {
        $teacher = User::factory()->create();
        $mine = $this->finished($teacher, 'Kəsrlər');
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->interpret($teacher, 'Kəsrlər testim kimi, amma 7-ci sinif üçün')
            ->assertOk()
            ->assertJson(['understood' => false, 'topic' => null, 'total' => null, 'needs' => null, 'reference_set_ids' => [$mine->id]]);

        // A server error or a non-JSON answer is the same: understood=false.
        $this->fake('not json at all');
        $this->interpret($teacher, 'Həndəsə, 10 sual')->assertOk()->assertJson(['understood' => false]);
        $this->fake([], 500);
        $this->interpret($teacher, 'Həndəsə, 12 sual')->assertOk()->assertJson(['understood' => false]);
    }

    public function test_no_api_key_means_no_call(): void
    {
        config(['services.openrouter.key' => null]);
        Http::fake();

        $this->interpret(User::factory()->create(), 'Kəsrlər')->assertOk()->assertJson(['understood' => false]);
        Http::assertNothingSent();
    }

    public function test_the_same_sentence_is_read_once(): void
    {
        $this->fake($this->answer(['topic' => 'Kəsrlər']));
        $teacher = User::factory()->create();

        $this->interpret($teacher, 'Kəsrlər')->assertJson(['topic' => 'Kəsrlər']);
        $this->interpret($teacher, '  Kəsrlər ')->assertJson(['topic' => 'Kəsrlər']);
        $this->interpret(User::factory()->create(), 'Kəsrlər')->assertJson(['topic' => 'Kəsrlər']);

        Http::assertSentCount(1);
    }

    public function test_validation_and_access(): void
    {
        $this->postJson('/api/question-sets/interpret', ['text' => 'Kəsrlər'])->assertUnauthorized();

        $student = User::factory()->student()->create();
        $this->actingAs($student, 'sanctum')->postJson('/api/question-sets/interpret', ['text' => 'Kəsrlər'])->assertForbidden();

        $teacher = User::factory()->create();
        $this->interpret($teacher, '')->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->interpret($teacher, str_repeat('a', 2001))->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->interpret($teacher, 'Kəsrlər', ['locale' => 'de'])->assertUnprocessable()->assertJsonValidationErrors('locale');
    }

    public function test_the_mix_keeps_stated_numbers(): void
    {
        $mix = app(ExamRequestInterpreter::class);
        $zero = array_fill_keys(['mcq', 'true_false', 'fill_blank', 'matching', 'ordering', 'open'], 0);

        // Only a total: the page's automatic balance decides the types.
        $this->assertSame(['total' => 20, 'counts' => null], $mix->mix(20, $zero, [], 50, 12));
        // Stated types without a total: their sum.
        $this->assertSame(['total' => 8, 'counts' => ['mcq' => 5, 'open' => 3]], $mix->mix(0, ['mcq' => 5, 'open' => 3] + $zero, [], 50, 12));
        // Test questions stated: the rest goes to open ones.
        $this->assertSame(['total' => 20, 'counts' => ['mcq' => 15, 'open' => 5]], $mix->mix(20, ['mcq' => 15] + $zero, [], 50, 12));
        // Only some types and no total: the default total among them.
        $this->assertSame(['total' => 8, 'counts' => ['mcq' => 4, 'open' => 4]], $mix->mix(0, $zero, ['mcq', 'open'], 50, 8));
        // A total smaller than its parts grows to them.
        $this->assertSame(['total' => 9, 'counts' => ['mcq' => 6, 'open' => 3]], $mix->mix(5, ['mcq' => 6, 'open' => 3] + $zero, [], 50, 12));
    }

    public function test_fold_ignores_azerbaijani_letters_case_and_punctuation(): void
    {
        $this->assertSame('kesrler 6 ci sinif', ExamRequestInterpreter::fold('KƏSRLƏR — 6-cı sinif!'));
        $this->assertSame('istilik ve isiq', ExamRequestInterpreter::fold('İstilik və işıq'));
    }
}
