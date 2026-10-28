<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamRequestInterpreter;
use App\Services\OpenRouterService;
use App\Support\FigureIntent;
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
            'subject' => '', 'course' => '', 'exam' => '', 'exam_subject' => '', 'grade' => '', 'topic' => '', 'total' => 0,
            'only' => [], 'difficulty' => '', 'assessment_type' => '', 'language' => '', 'written_in' => '', 'sector' => '', 'reference' => '',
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

    public function test_the_topic_question_gives_an_example_from_the_subject(): void
    {
        $this->assertSame('Hansı mövzu? — məs. İsim', ExamRequestInterpreter::askTopic('Hansı mövzu? — məs. Kəsrlər', 'subj_azlang', 'az'));
        $this->assertSame('Какая тема? — например, Материки', ExamRequestInterpreter::askTopic(null, 'subj_geography', 'ru'));
        $this->assertSame('Hansı mövzu? — məs. Kəsrlər', ExamRequestInterpreter::askTopic(null, 'subj_math', 'az'));
        $this->assertSame('Hansı mövzu? — məs. Kəsrlər', ExamRequestInterpreter::askTopic(null, null, 'az'));
        // The model's own fitting example stays.
        $this->assertSame('Hansı mövzu? — məs. Feil', ExamRequestInterpreter::askTopic('Hansı mövzu? — məs. Feil', 'subj_azlang', 'az'));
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

    public function test_azerbaijani_language_in_a_russian_sentence_is_written_in_azerbaijani(): void
    {
        $this->fake($this->answer([
            'subject' => 'subj_azlang', 'grade' => '5', 'total' => 10, 'written_in' => 'Russian', 'sector' => 'ru',
        ]));
        $teacher = User::factory()->create();

        $this->interpret($teacher, 'тест по азербайджанскому языку, 5 класс, русский сектор, 10 вопросов', ['locale' => 'ru'])
            ->assertOk()
            ->assertJson([
                'subject' => 'subj_azlang',
                'grade' => '5',
                'sector' => 'ru',
                'language' => 'Azerbaijani',
                'sentence_language' => 'Russian',
            ]);

        // The schema asks for the sector, strictly.
        Http::assertSent(fn (Request $r) => in_array('sector', $r['response_format']['json_schema']['schema']['required'], true)
            && $r['response_format']['json_schema']['schema']['properties']['sector']['enum'] === ['', 'az', 'ru', 'en']);
    }

    public function test_the_russian_sector_writes_other_subjects_in_russian(): void
    {
        $this->fake($this->answer(['subject' => 'subj_physics', 'grade' => '8', 'written_in' => 'Azerbaijani', 'sector' => 'ru']));
        $teacher = User::factory()->create();

        $this->interpret($teacher, 'rus bölməsi üçün fizika 8')
            ->assertOk()
            ->assertJson(['subject' => 'subj_physics', 'sector' => 'ru', 'language' => 'Russian']);
    }

    public function test_an_asked_language_wins_over_subject_and_sector(): void
    {
        $this->fake($this->answer(['subject' => 'subj_azlang', 'grade' => '7', 'language' => 'English', 'sector' => 'ru', 'written_in' => 'Azerbaijani']));
        $teacher = User::factory()->create();

        $this->interpret($teacher, 'Azərbaycan dili, 7-ci sinif, rus bölməsi, ingilis dilində')
            ->assertOk()
            ->assertJson(['sector' => 'ru', 'language' => 'English']);

        $this->assertSame('Azerbaijani', ExamRequestInterpreter::defaultLanguage('subj_azlang', null));
        // Literature is not pinned: Russian and English literature classes exist.
        $this->assertNull(ExamRequestInterpreter::defaultLanguage('subj_azlit', null));
        $this->assertNull(ExamRequestInterpreter::defaultLanguage('subj_azlit', 'ru'));
        $this->assertNull(ExamRequestInterpreter::defaultLanguage('subj_english', 'ru'));
        $this->assertNull(ExamRequestInterpreter::defaultLanguage('subj_math', null));
        $this->assertSame('Azerbaijani', ExamRequestInterpreter::defaultLanguage('subj_math', 'az'));
        $this->assertSame('English', ExamRequestInterpreter::defaultLanguage('subj_math', 'en'));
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

    public function test_the_word_imtahan_and_a_grade_are_not_a_named_exam(): void
    {
        $this->fake($this->answer([
            'exam' => 'buraxilis-9', 'exam_subject' => 'subj_math', 'subject' => 'subj_geography', 'topic' => 'Ümumi',
        ]));

        $this->interpret(User::factory()->create(), 'imtahan yarat 9-lar üçün, coğrafiya, ümumi')
            ->assertOk()
            ->assertJson(['exam' => null, 'exam_subject' => null, 'subject' => 'subj_geography', 'grade' => '9']);
    }

    public function test_a_course_is_not_a_school_subject(): void
    {
        $this->fake($this->answer(['course' => 'Python', 'subject' => 'subj_informatics', 'total' => 10]));

        $this->interpret(User::factory()->create(), '15 yaşlı uşaqlar üçün python 10 sual')
            ->assertOk()
            ->assertJson(['course' => 'Python', 'subject' => null, 'grade' => null]);
    }

    public function test_with_a_grade_python_stays_school_informatics(): void
    {
        $this->fake($this->answer(['course' => 'Python', 'subject' => 'subj_informatics', 'grade' => '9']));

        $this->interpret(User::factory()->create(), '9-cu sinif, python')
            ->assertOk()
            ->assertJson(['course' => null, 'subject' => 'subj_informatics', 'grade' => '9']);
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
        $this->interpret($teacher, 'Həndəsə, 12 sual')->assertOk()->assertJson(['understood' => false, 'total' => 12]);
    }

    public function test_a_failed_call_still_keeps_the_numbers_the_sentence_says(): void
    {
        $teacher = User::factory()->create();
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->interpret($teacher, '20 sual, 10-u açıq 2ci sinif Toplama 100 qədər')
            ->assertOk()
            ->assertJson(['understood' => false, 'total' => 20, 'counts' => ['mcq' => 10, 'open' => 10]]);
        $this->interpret($teacher, '2 variant, 15 sual, Kəsrlər')
            ->assertOk()
            ->assertJson(['understood' => false, 'total' => 15, 'variants' => 2, 'counts' => null]);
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

    public function test_variants_are_read_and_the_total_is_per_variant(): void
    {
        $this->fake($this->answer([
            'subject' => 'subj_math', 'grade' => '11', 'topic' => 'Интегралы', 'variants' => 2, 'total' => 5,
            'counts' => ['open' => 5], 'only' => ['open'], 'difficulty' => 'hard', 'written_in' => 'Russian',
        ]));

        $this->interpret(User::factory()->create(), 'создай тест по интегралам, 11-ый класс. 2 варианта по 5 вопросов. но очень сложных только открытых вопросов.', ['locale' => 'ru'])
            ->assertOk()
            ->assertJson([
                'variants' => 2, 'total' => 5, 'counts' => ['open' => 5], 'difficulty' => 'hard',
                'grade' => '11', 'topic' => 'Интегралы', 'sentence_language' => 'Russian',
            ]);

        // The model is told that the total is per variant, and may answer a number of variants.
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], 'questions in EACH variant')
            && isset($r['response_format']['json_schema']['schema']['properties']['variants']));
    }

    public function test_variants_in_azerbaijani_and_out_of_range(): void
    {
        $reply = fn (array $fields) => Http::response(['choices' => [['message' => ['content' => json_encode($this->answer($fields))]]]]);
        Http::fake(['*' => Http::sequence()
            ->pushResponse($reply(['topic' => 'Kəsrlər', 'variants' => 2, 'total' => 10]))
            ->pushResponse($reply(['topic' => 'Kəsrlər', 'variants' => 1]))
            ->pushResponse($reply(['topic' => 'Kəsrlər', 'variants' => 40]))]);
        $teacher = User::factory()->create();

        $this->interpret($teacher, 'Kəsrlər, 2 variant, hərəsində 10 sual')
            ->assertOk()
            ->assertJson(['variants' => 2, 'total' => 10, 'counts' => null]);

        // One variant is no variants; too many are capped.
        $this->interpret($teacher, 'Kəsrlər, 1 variant')->assertJsonPath('variants', null);
        $this->interpret($teacher, 'Kəsrlər, 40 variant')->assertJsonPath('variants', 10);
    }

    public function test_a_count_next_to_variants_is_per_variant_unless_said_in_all(): void
    {
        $reply = fn (array $fields) => Http::response(['choices' => [['message' => ['content' => json_encode($this->answer($fields))]]]]);
        Http::fake(['*' => Http::sequence()
            ->pushResponse($reply(['grade' => '11', 'variants' => 2, 'total' => 10]))
            ->pushResponse($reply(['grade' => '11', 'variants' => 2, 'total' => 10]))
            ->pushResponse($reply(['grade' => '11', 'variants' => 2, 'total' => 20]))
            ->pushResponse($reply(['grade' => '11', 'variants' => 2, 'total' => 20]))]);
        $teacher = User::factory()->create();

        // The model divided; the teacher meant 20 in each.
        $this->interpret($teacher, '11-ci sinif 2 variant, 20 sual')->assertOk()->assertJson(['variants' => 2, 'total' => 20]);
        $this->interpret($teacher, '11 класс, 2 варианта, 20 вопросов', ['locale' => 'ru'])->assertJson(['variants' => 2, 'total' => 20]);
        // "In all" does divide.
        $this->interpret($teacher, '11-ci sinif 2 variant, cəmi 20 sual')->assertJson(['variants' => 2, 'total' => 10]);
        $this->interpret($teacher, '11 класс, 2 варианта, всего 20 вопросов', ['locale' => 'ru'])->assertJson(['total' => 10]);
    }

    public function test_a_count_lands_on_the_type_written_after_it(): void
    {
        $sentence = '11-ci sinif riyaziyyat: matrislər və determinantlar (toplama, hasil, transponə, tərs matris, determinant, ranq), 8 sual, 2 boşluq doldurma';
        $this->fake($this->answer(['subject' => 'subj_math', 'grade' => '11', 'topic' => 'Matrislər', 'total' => 8, 'counts' => ['mcq' => 2, 'fill_blank' => 6]]));
        $this->interpret(User::factory()->create(), $sentence)->assertOk()
            ->assertJson(['total' => 8, 'counts' => ['mcq' => 6, 'fill_blank' => 2]]);
    }

    public function test_stated_numbers_are_read_from_the_sentence(): void
    {
        $zero = array_fill_keys(\App\Models\Question::TYPES, 0);
        $read = fn (string $s, array $counts = [], array $only = [], int $total = 0, int $variants = 0) => ExamRequestInterpreter::statedNumbers($s, $variants, $total, [...$zero, ...$counts], $only, 50);

        [, $c] = $read('15 sual, 3-ü açıq', ['open' => 3]);
        $this->assertSame(3, $c['open']);
        [, $c, $only] = $read('8 sual, 2 boşluq doldurma', ['mcq' => 2], ['fill_blank']);
        $this->assertSame([2, 0], [$c['fill_blank'], $c['mcq']]);
        $this->assertSame([], $only, '"only" needs a word for it');
        [, , $only] = $read('yalnız açıq suallar, 5 sual', ['open' => 5], ['open']);
        $this->assertSame(['open'], $only);
        [, $c] = $read('10 вопросов, 4 открытых, 2 на соответствие');
        $this->assertSame([4, 2], [$c['open'], $c['matching']]);
        [, $c] = $read('12 questions, 3 true/false and 2 fill in the blank');
        $this->assertSame([3, 2], [$c['true_false'], $c['fill_blank']]);
        // Answer options are not variants, and a bracketed topic list is not counts.
        [$total] = $read('10 sual, 4 variantlı', [], [], 10);
        $this->assertSame(10, $total);
        [, $c] = $read('Mövzular (1 toplama, 2 hasil), 8 sual', ['mcq' => 8]);
        $this->assertSame(8, $c['mcq'], 'nothing stated by type: the model\'s counts stand');
    }

    public function test_the_figure_hint_fits_what_the_test_is_about(): void
    {
        $reply = fn (array $fields) => Http::response(['choices' => [['message' => ['content' => json_encode($this->answer($fields))]]]]);
        Http::fake(['*' => Http::sequence()
            ->pushResponse($reply(['subject' => 'subj_geography', 'grade' => '7']))
            ->pushResponse($reply(['subject' => 'subj_biology', 'grade' => '8', 'topic' => 'Həzm sistemi']))
            ->pushResponse($reply(['topic' => 'Həzm sistemi', 'grade' => '8']))
            ->pushResponse($reply(['course' => 'Python', 'topic' => 'Funksiyalar']))
            ->pushResponse($reply(['subject' => 'subj_math', 'grade' => '8', 'topic' => 'Üçbucaqlar']))
            ->pushResponse($reply(['subject' => 'subj_math', 'grade' => '9', 'topic' => 'Kvadratik funksiya']))
            ->pushResponse($reply(['subject' => 'subj_math', 'grade' => '7', 'topic' => 'Statistika və diaqramlar']))
            ->pushResponse($reply(['subject' => 'subj_math', 'grade' => '5', 'topic' => 'Kəsrlər']))
            ->pushResponse($reply(['subject' => 'subj_azlang', 'grade' => '5', 'topic' => 'İsim']))]);
        $teacher = User::factory()->create();

        $hint = fn (string $text) => $this->interpret($teacher, $text)->assertOk()->json('figure_hint');
        $this->assertSame('map', $hint('Coğrafiya, 7-ci sinif'));
        $this->assertSame('picture', $hint('Həzm sistemi, 8-ci sinif'));
        // The topic alone says it: the body is shown in pictures.
        $this->assertSame('picture', $hint('Həzm sistemi 8-ci sinif üçün'));
        $this->assertNull($hint('python funksiyalar'));
        $this->assertSame('figures', $hint('Üçbucaqlar, 8-ci sinif'));
        $this->assertSame('graphs', $hint('Kvadratik funksiya, 9-cu sinif'));
        $this->assertSame('graphs', $hint('Statistika və diaqramlar, 7-ci sinif'));
        $this->assertNull($hint('Kəsrlər, 5-ci sinif'));
        $this->assertNull($hint('İsim, 5-ci sinif'));
    }

    public function test_figures_asked_for_tick_the_item_and_reach_the_writer(): void
    {
        $reply = fn (array $fields) => Http::response(['choices' => [['message' => ['content' => json_encode($this->answer($fields))]]]]);
        Http::fake(['*' => Http::sequence()
            ->pushResponse($reply(['subject' => 'subj_biology', 'topic' => 'Həzm sistemi', 'instructions' => 'şəkillər olsun']))
            ->pushResponse($reply(['subject' => 'subj_geography', 'topic' => 'Çaylar', 'written_in' => 'Azerbaijani']))
            ->pushResponse($reply(['subject' => 'subj_biology', 'topic' => 'Клетка', 'written_in' => 'Russian']))
            ->pushResponse($reply(['subject' => 'subj_math', 'topic' => 'Funksiyanın qrafiki']))
            ->pushResponse($reply(['subject' => 'subj_biology', 'topic' => 'Həzm sistemi', 'instructions' => 'şəkilsiz']))]);
        $teacher = User::factory()->create();

        // Said and already in the instructions: kept as the model wrote it.
        $this->interpret($teacher, 'Həzm sistemi, şəkillər olsun')
            ->assertJson(['figure_hint' => 'picture', 'figures_asked' => true, 'instructions' => 'şəkillər olsun']);

        // Said but left out of the instructions: added, so the writer draws them.
        $this->interpret($teacher, 'Çaylar, xəritə ilə')
            ->assertJson(['figure_hint' => 'map', 'figures_asked' => true, 'instructions' => 'xəritə ilə']);
        $this->interpret($teacher, 'тест про клетку с картинками', ['locale' => 'ru'])
            ->assertJson(['figure_hint' => 'picture', 'figures_asked' => true, 'instructions' => 'с картинками']);

        // A topic that holds the word is not a request.
        $this->interpret($teacher, 'Funksiyanın qrafiki, 9-cu sinif')
            ->assertJson(['figure_hint' => 'graphs', 'figures_asked' => false, 'instructions' => null]);

        // Refused is not asked.
        $this->interpret($teacher, 'Həzm sistemi, şəkilsiz')
            ->assertJson(['figures_asked' => false, 'instructions' => 'şəkilsiz']);
    }

    public function test_figures_asked_words_in_three_languages(): void
    {
        foreach (['şəkilli suallar', 'şəkillər olsun', 'xəritə ilə', 'qrafiklərlə', 'fiqurlarla', 'с картинками', 'с картой', 'with pictures', 'with a map'] as $said) {
            $this->assertNotNull(FigureIntent::asked("Test, {$said}"), $said);
            $this->assertTrue(OpenRouterService::mentionsFigures($said), $said);
        }
        foreach (['Kəsrlər, 10 sual', 'тест по истории', 'şəkilsiz olsun', 'без рисунков'] as $said) {
            $this->assertNull(FigureIntent::asked($said), $said);
        }
    }
}
