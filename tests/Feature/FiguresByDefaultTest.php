<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\CurriculumBook;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\CurriculumGrounding;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * A drawn topic (geometry, graphs, physics, maps) is told how many of its
 * questions show a figure — about N of M, never all — and one that comes
 * back short gets the missing figures drawn afterwards, question by
 * question, without its text or answer changing. Topics that are not drawn
 * get no push. And the teacher's topic beats the textbook.
 */
class FiguresByDefaultTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{kind: string, data: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'features.figures' => true,
            'services.figures.render_url' => null,
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.interpret_model' => 'test-lite',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
    }

    private static function reply(array $content): PromiseInterface
    {
        return Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => json_encode($content, JSON_UNESCAPED_UNICODE)]]]]);
    }

    private static function triangle(): array
    {
        return [
            'slot' => 'question', 'kind' => 'shape', 'image_query' => '', 'objects' => [], 'functions' => [], 'areas' => [],
            'segments' => [], 'points' => [], 'lines' => [], 'xlabel' => '', 'ylabel' => '', 'solid' => [], 'chart' => [],
            'physics' => [], 'circuit' => [], 'map' => [],
            'shape' => ['shape' => 'triangle', 'dims' => ['a' => 7, 'b' => 8, 'c' => 5], 'vertices' => ['A', 'B', 'C'], 'sides' => ['5 sm', '7 sm', ''], 'angles' => [], 'show' => []],
            'alt' => 'ABC üçbucağı',
        ];
    }

    private static function question(string $prompt): array
    {
        return [
            'type' => 'mcq', 'prompt' => $prompt, 'passage' => '', 'pairs' => [], 'accept' => [],
            'options' => ['10', '12', '14', '16'], 'answer' => '12', 'explanation' => 'Heron.',
            'bloom' => 'apply', 'difficulty' => 'medium', 'skill' => 'hesablama', 'points' => 1, 'figures' => [],
        ];
    }

    /**
     * Fake OpenRouter: the exam (or each part) comes back with $prompts and
     * no figures; a figure asked for on its own is a triangle.
     *
     * @param  list<string>  $prompts
     * @param  list<array<string, mixed>>|null  $outline
     */
    private function fakeAi(array $prompts, ?array $outline = null): void
    {
        Http::fake(function (Request $request) use ($prompts, $outline) {
            $data = $request->data();
            $name = (string) ($data['response_format']['json_schema']['name'] ?? '');
            $this->sent[] = ['kind' => $name, 'data' => $data];

            return match ($name) {
                'exam_outline' => self::reply(['items' => $outline ?? []]),
                'question_figure' => self::reply(['figure' => self::triangle()]),
                'key_check' => self::reply(['solved' => [], 'explained' => []]),
                default => self::reply(['language' => 'Azerbaijani', 'questions' => array_map(self::question(...), $prompts)]),
            };
        });
    }

    private function set(string $title, string $subject, int $mcq, array $extra = []): QuestionSet
    {
        return QuestionSet::create(array_merge([
            'user_id' => User::factory()->create()->id, 'title' => $title, 'subject' => $subject, 'grade' => 8,
            'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_PROCESSING, 'num_mcq' => $mcq, 'num_open' => 0,
            'blueprint' => ['counts' => ['mcq' => $mcq]], 'credits_spent' => 0,
        ], $extra));
    }

    private function kinds(string $kind): array
    {
        return array_values(array_filter($this->sent, fn ($s) => $s['kind'] === $kind));
    }

    public function test_a_geometry_set_with_no_figures_gets_them_added_up_to_the_target_and_the_text_unchanged(): void
    {
        $prompts = [
            'ABC üçbucağında AB = 5 sm, BC = 7 sm, AC = 8 sm. Sahəni tapın.',
            'ABC üçbucağında AB = 6 sm, BC = 6 sm, AC = 8 sm. Perimetri tapın.',
            'KLM üçbucağında KL = 9 sm, LM = 12 sm, KM = 15 sm. Sahəni tapın.',
            'DEF üçbucağında DE = 4 sm, EF = 5 sm, DF = 6 sm. Ən böyük bucağın kosinusunu tapın.',
            'PQR üçbucağında PQ = 3 sm, QR = 4 sm, PR = 5 sm. Hündürlüyü tapın.',
        ];
        $this->fakeAi($prompts);
        Log::spy();
        $set = $this->set('Üçbucağın sahəsi', 'Riyaziyyat', 5);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $questions = $set->questions()->orderBy('position')->get();
        // 70% of 5, rounded, and never all five.
        $this->assertSame(4, $questions->whereNotNull('figure')->count());
        $this->assertCount(4, $this->kinds('question_figure'));
        $this->assertSame('triangle', $questions->whereNotNull('figure')->first()->figure['shape']);
        // The text and the answers are exactly what was written.
        $this->assertEqualsCanonicalizing($prompts, $questions->pluck('prompt')->all());
        foreach ($questions as $q) {
            $this->assertSame('12', $q->answer);
        }

        // The writer was told plainly, with the ceiling.
        $system = $this->kinds('exam')[0]['data']['messages'][0]['content'];
        $this->assertStringContainsString('FIGURES ARE EXPECTED', $system);
        $this->assertStringContainsString('about 4 of the 5 questions', $system);
        $this->assertStringContainsString('never the answer', $system);
        // The figure-only call carries the answer as something not to draw.
        $this->assertStringContainsString('must not appear on the figure', $this->kinds('question_figure')[0]['data']['messages'][1]['content']);

        Log::shouldHaveReceived('info')->withArgs(fn ($m) => $m === 'figures: wanted 4 (geometry), got 0, added 4, dropped 0')->once();
    }

    public function test_the_safety_net_never_goes_past_the_target(): void
    {
        $prompts = array_map(fn ($i) => "ABC üçbucağında AB = {$i} sm, BC = ".($i + 2).' sm, AC = '.($i + 3).' sm. Sahəni tapın.', range(3, 6));
        // Two questions already have figures: only one more is drawn (target 3 of 4).
        Http::fake(function (Request $request) use ($prompts) {
            $data = $request->data();
            $name = (string) ($data['response_format']['json_schema']['name'] ?? '');
            $this->sent[] = ['kind' => $name, 'data' => $data];
            if ($name === 'question_figure') {
                return self::reply(['figure' => self::triangle()]);
            }
            if ($name === 'key_check') {
                return self::reply(['solved' => [], 'explained' => []]);
            }
            $qs = array_map(self::question(...), $prompts);
            $qs[0]['figures'] = $qs[1]['figures'] = [self::triangle()];

            return self::reply(['language' => 'Azerbaijani', 'questions' => $qs]);
        });
        $set = $this->set('Üçbucaq', 'Riyaziyyat', 4);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        // Got 2 of a target of 3 is close enough: nothing added.
        $this->assertCount(0, $this->kinds('question_figure'));
        $this->assertSame(2, $set->questions()->whereNotNull('figure')->count());
    }

    public function test_definitions_and_topics_that_are_not_drawn_get_no_figures_pushed(): void
    {
        $this->fakeAi(['2/3 + 1/6 cəmini tapın.', '3/4 kəsrini sadələşdirin.', '5/8 və 3/8 kəsrlərini müqayisə edin.']);
        $set = $this->set('Kəsrlər', 'Riyaziyyat', 3, ['grade' => 6]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $this->assertCount(0, $this->kinds('question_figure'));
        $system = $this->kinds('exam')[0]['data']['messages'][0]['content'];
        $this->assertStringNotContainsString('FIGURES ARE EXPECTED', $system);
        $this->assertStringContainsString('never as decoration', $system);
        $this->assertSame(0, $set->questions()->whereNotNull('figure')->count());

        // A geometry test of definitions only: nothing concrete to draw.
        $this->sent = [];
        $this->fakeAi(['Üçbucaq nədir?', 'Hansı üçbucaq bərabəryanlı adlanır?', 'Üçbucağın sahəsinin düsturu hansıdır?']);
        $set = $this->set('Üçbucaq', 'Riyaziyyat', 3);
        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');
        $this->assertCount(0, $this->kinds('question_figure'));
    }

    public function test_the_plan_marks_which_items_carry_a_figure_and_each_part_is_told(): void
    {
        $outline = [];
        foreach (range(1, 10) as $i) {
            $outline[] = ['type' => 'mcq', 'subtopic' => 'sahə', 'idea' => "idea {$i}", 'figure' => $i <= 7 ? 'geometry' : 'none'];
        }
        $this->fakeAi(['ABC üçbucağında AB = 5 sm, BC = 7 sm, AC = 8 sm. Sahəni tapın.'], $outline);
        $set = $this->set('Üçbucağın sahəsi', 'Riyaziyyat', 10);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $plan = $this->kinds('exam_outline')[0]['data'];
        $this->assertStringContainsString('about 7 of the 10 items carry a figure, not more', $plan['messages'][0]['content']);
        $this->assertContains('figure', $plan['response_format']['json_schema']['schema']['properties']['items']['items']['required']);
        // Pictures can be planned too (a teacher asking "с картинками").
        $this->assertContains('picture', $plan['response_format']['json_schema']['schema']['properties']['items']['items']['properties']['figure']['enum']);

        // (A third exam call tops up the mix: the fake writes one question per part.)
        $parts = array_values(array_filter($this->kinds('exam'), fn ($p) => str_contains($p['data']['messages'][1]['content'][0]['text'], 'written in parts')));
        $this->assertCount(2, $parts);
        $first = $parts[0]['data']['messages'][1]['content'][0]['text'];
        $this->assertStringContainsString('1. [mcq] sahə – idea 1 [figure: geometry]', $first);
        $this->assertStringContainsString('Each item marked [figure: …]', $first);
        $this->assertStringContainsString('about 5 of the 5 questions – the items marked', $parts[0]['data']['messages'][0]['content']);
        // The second part has two marked items of five; the other parts' list carries no marks.
        $second = $parts[1]['data']['messages'][1]['content'][0]['text'];
        $this->assertStringContainsString('about 2 of the 5 questions', $parts[1]['data']['messages'][0]['content']);
        $this->assertStringNotContainsString('idea 1 [figure', $second);
    }

    public function test_the_teachers_topic_beats_the_textbook(): void
    {
        $book = CurriculumBook::create([
            'source_id' => '511', 'curriculum' => 'Azerbaijani national curriculum', 'subject_key' => 'math', 'grade' => 11,
            'title' => 'Riyaziyyat - 11', 'ingested_at' => now(),
            'topics' => ['1.1. Fəzada Dekart koordinat sistemi', '1.2. Vektorlar', '2.1. Törəmə'],
        ]);
        $book->chapters()->createMany([
            ['section' => '1.1', 'title' => 'Fəzada Dekart koordinat sistemi', 'position' => 1, 'text' => 'Oktantlar. Fəzada iki nöqtə arasındakı məsafə. Koordinat üçbucağı.'],
            ['section' => '1.2', 'title' => 'Vektorlar', 'position' => 2, 'text' => 'Vektorların toplanması üçbucaq qaydası ilə.'],
            ['section' => '2.1', 'title' => 'Törəmə', 'position' => 3, 'text' => 'Funksiyanın törəməsi.'],
        ]);
        $grounding = app(CurriculumGrounding::class);

        // A word in the text is not enough: no chapter is about triangles.
        $this->assertSame([], $grounding->contextFor($book, 'Üçbucaq')['chapters']);
        $this->assertSame([], $grounding->contextFor($book, 'Üçbucağın sahəsi')['chapters']);
        // A chapter that is the topic still comes with its lesson.
        $this->assertSame('1.2', $grounding->contextFor($book, 'Vektorlar')['chapters'][0]['section']);

        $this->fakeAi(['ABC üçbucağında AB = 5 sm, BC = 7 sm, AC = 8 sm. Sahəni tapın.']);
        $set = $this->set('Üçbucaq', 'Riyaziyyat', 1, ['grade' => 11, 'curriculum' => 'Azerbaijani national curriculum']);
        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $exam = $this->kinds('exam')[0]['data'];
        $body = json_encode($exam, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString("The TEACHER'S TOPIC is binding", $exam['messages'][0]['content']);
        $this->assertStringContainsString('Never switch to a different topic from the list', $exam['messages'][0]['content']);
        $this->assertStringNotContainsString('Stay STRICTLY', $body);
        $this->assertStringNotContainsString('CURRICULUM LESSON', $body);
        $this->assertStringContainsString('is not a chapter of this book: this is revision', $body);
    }

    public function test_fractions_get_fraction_figures_and_never_a_chart_of_the_shaded_parts(): void
    {
        $blank = ['slot' => 'question', 'image_query' => '', 'objects' => [], 'functions' => [], 'areas' => [], 'segments' => [], 'points' => [],
            'lines' => [], 'xlabel' => '', 'ylabel' => '', 'solid' => [], 'shape' => [], 'physics' => [], 'circuit' => [], 'map' => [], 'alt' => ''];
        $fraction = ['kind' => 'fraction', 'chart' => [], 'fraction' => ['shape' => 'circle', 'parts' => 8, 'shaded' => 3, 'wholes' => 1]] + $blank;
        $chart = ['kind' => 'chart', 'fraction' => [], 'chart' => ['type' => 'bar', 'categories' => ['Rənglənmiş', 'Rənglənməmiş'], 'series' => [['label' => '', 'values' => [3, 5]]]]] + $blank;
        Http::fake(function (Request $request) use ($fraction, $chart) {
            $data = $request->data();
            $name = (string) ($data['response_format']['json_schema']['name'] ?? '');
            $this->sent[] = ['kind' => $name, 'data' => $data];
            if ($name === 'key_check') {
                return self::reply(['solved' => [], 'explained' => []]);
            }
            $qs = array_map(self::question(...), ['Şəkildə dairənin rənglənmiş hissəsi hansı kəsrdir?', 'Zolağın rənglənmiş hissəsini kəsrlə yazın.', '2/3 + 1/6 cəmini tapın.']);
            $qs[0]['figures'] = [$fraction];
            $qs[1]['figures'] = [$chart];

            return self::reply(['language' => 'Azerbaijani', 'questions' => $qs]);
        });
        Log::spy();
        $set = $this->set('Kəsrlər', 'Riyaziyyat', 3, ['grade' => 6]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $figures = $set->questions()->whereNotNull('figure')->pluck('figure');
        $this->assertSame(['fraction'], $figures->pluck('kind')->unique()->values()->all());
        $this->assertSame(['v' => 1, 'kind' => 'fraction', 'shape' => 'circle', 'parts' => 8, 'shaded' => 3], $figures->first());
        $system = $this->kinds('exam')[0]['data']['messages'][0]['content'];
        $this->assertStringContainsString('A FEW FIGURES FIT', $system);
        $this->assertStringContainsString('kind "fraction"', $system);
        $this->assertCount(0, $this->kinds('question_figure'), 'never forced');
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === 'generation: dropped a figure that does not fit its question' && ($c['kind'] ?? null) === 'chart')->atLeast()->once();
    }

    public function test_the_physics_writer_is_shown_a_whole_force_diagram(): void
    {
        $this->fakeAi(['Cismə 10 N qüvvə təsir edir. Təcili tapın.']);
        $set = $this->set('Nyutonun qanunları', 'Fizika', 2, ['grade' => 9]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        $system = $this->kinds('exam')[0]['data']['messages'][0]['content'];
        $this->assertStringContainsString('FIGURES ARE EXPECTED', $system);
        $this->assertStringContainsString('"scene": "floor"', $system);
        $this->assertStringContainsString('"direction": "right"', $system);
    }

    public function test_a_programming_test_gets_no_graphs_and_is_told_function_means_code(): void
    {
        $this->fakeAi(['Write a Python function that returns the square of a number.']);
        $set = $this->set('Python funksiyaları', 'Python', 1, ['grade' => null]);

        GenerateExamJob::dispatchSync($set->id, 'English');

        $system = $this->kinds('exam')[0]['data']['messages'][0]['content'];
        $this->assertStringContainsString("'function' means a code function", $system);
        $this->assertStringContainsString('matplotlib', $system);
        $this->assertStringNotContainsString('FIGURES ARE EXPECTED', $system);
        $this->assertCount(0, $this->kinds('question_figure'));
    }
}
