<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Jobs\RefineExamJob;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Support\FigureImages;
use App\Support\FigureSpec;
use App\Support\PhysicsScene;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Figures under questions: what may be stored, that it reaches every place
 * a question is shown, and that exports draw it from the renderer's PNG.
 */
class FigureTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = ['kind' => 'graph', 'functions' => [['expr' => 'x^2-4x+3', 'label' => 'y=x^2-4x+3']], 'points' => [['x' => 2, 'y' => -1, 'label' => 'T']]];

    public function test_a_graph_is_kept_and_versioned(): void
    {
        $clean = FigureSpec::clean(self::GRAPH + ['alt' => 'Parabola']);

        $this->assertSame(1, $clean['v']);
        $this->assertSame('graph', $clean['kind']);
        $this->assertSame([['expr' => 'x^2-4x+3', 'label' => 'y=x^2-4x+3']], $clean['functions']);
        $this->assertSame([['x' => 2, 'y' => -1, 'label' => 'T']], $clean['points']);
        $this->assertSame('Parabola', $clean['alt']);
    }

    public function test_typed_symbols_are_normalised(): void
    {
        $clean = FigureSpec::clean(['kind' => 'graph', 'functions' => [['expr' => '2π·x − 1']]]);

        $this->assertSame('2pi*x - 1', $clean['functions'][0]['expr']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function rejected(): array
    {
        return [
            'not an array' => ['graph'],
            'unknown kind' => [['kind' => 'video']],
            'nothing to draw' => [['kind' => 'graph', 'functions' => []]],
            'code in an expression' => [['kind' => 'graph', 'functions' => [['expr' => 'system(x)']]]],
            'markup in an expression' => [['kind' => 'graph', 'functions' => [['expr' => '<script>']]]],
            'unknown solid' => [['kind' => 'solid', 'shape' => 'torus']],
        ];
    }

    #[DataProvider('rejected')]
    public function test_what_cannot_be_drawn_is_dropped(mixed $figure): void
    {
        $this->assertNull(FigureSpec::clean($figure));
    }

    public function test_bad_parts_are_dropped_and_the_rest_kept(): void
    {
        $clean = FigureSpec::clean([
            'kind' => 'graph',
            'functions' => [['expr' => 'x^2'], ['expr' => 'eval(x)'], ...array_fill(0, 10, ['expr' => 'x'])],
            'points' => [['x' => 'a', 'y' => 1], ['x' => 1e9, 'y' => 0], ['x' => 1, 'y' => 1, 'label' => '<b>A</b>']],
            'view' => ['xmin' => 5, 'xmax' => -5, 'ymin' => 0, 'ymax' => 1],
            'lines' => [['axis' => 'z', 'at' => 1], ['axis' => 'x', 'at' => 1]],
        ]);

        $this->assertCount(5, $clean['functions']);
        $this->assertSame([['x' => 1, 'y' => 1, 'label' => 'A']], $clean['points']);
        $this->assertArrayNotHasKey('view', $clean);
        $this->assertSame([['axis' => 'x', 'at' => 1]], $clean['lines']);
    }

    public function test_a_solid_keeps_its_dimensions_labels_and_view(): void
    {
        $clean = FigureSpec::clean([
            'kind' => 'solid', 'shape' => 'cylinder',
            'dims' => ['r' => 3, 'h' => 8, 'a' => -1],
            'labels' => ['r' => 'r = 3 sm', 'h' => 'h', 'zz' => 'no'],
            'show' => ['hidden' => true, 'radius' => true],
            'view' => ['azimuth' => 400, 'elevation' => 20],
        ]);

        $this->assertSame(['r' => 3, 'h' => 8], $clean['dims']);
        $this->assertSame(['r' => 'r = 3 sm', 'h' => 'h'], $clean['labels']);
        $this->assertSame(['azimuth' => 180, 'elevation' => 20], $clean['view']);
    }

    public function test_the_figure_is_saved_and_reaches_the_quiz_and_results(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'group_id' => $group = (string) Str::uuid(), 'title' => 'Parabola', 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0]);

        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [
            ['type' => 'mcq', 'prompt' => 'Təpə nöqtəsi?', 'options' => ['(2; −1)', '(1; 2)'], 'answer' => '(2; −1)', 'points' => 1, 'figure' => self::GRAPH + ['junk' => 1]],
            ['type' => 'open', 'prompt' => 'Fiqursuz', 'answer' => 'x', 'points' => 1, 'figure' => ['kind' => 'nope']],
        ]])->assertOk()->assertJsonPath('questions.0.figure.kind', 'graph');

        [$withFigure, $without] = $set->fresh()->questions;
        $this->assertArrayNotHasKey('junk', $withFigure->figure);
        $this->assertNull($without->figure);

        $quiz = Quiz::create(['user_id' => $teacher->id, 'group_id' => $group, 'title' => 'Q', 'code' => 'FIG123', 'is_open' => true, 'password_required' => false, 'show_results' => true]);
        $this->app['auth']->forgetGuards();
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Aysel'])->assertOk();
        $this->assertSame('x^2-4x+3', $start->json('questions.0.figure.functions.0.expr'));
        $this->assertNull($start->json('questions.1.figure'));
    }

    public function test_exports_embed_the_renderers_png_and_cache_it(): void
    {
        Storage::fake('local');
        config(['services.figures.render_url' => 'https://app.test/api/figure', 'services.figures.secret' => 's3cret']);
        $png = $this->png(960, 720);
        Http::fake(['app.test/*' => Http::response($png, 200, ['Content-Type' => 'image/png', 'X-Figure-Width' => '480'])]);
        $figure = FigureSpec::clean(self::GRAPH);

        $html = FigureImages::html($figure);

        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode($png).'"', $html);
        $this->assertStringContainsString('width="400"', $html);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Figure-Secret', 's3cret') && $r['figure']['kind'] === 'graph');

        // Second time from the disk cache, no request.
        FigureImages::flushMemory();
        Http::fake(fn () => throw new \RuntimeException('should not be called'));
        $this->assertStringContainsString('data:image/png', FigureImages::html($figure));
    }

    public function test_a_figure_the_renderer_rejects_is_reported_and_left_out(): void
    {
        Storage::fake('local');
        config(['services.figures.render_url' => 'https://app.test/api/figure', 'services.figures.secret' => 's3cret']);
        Http::fake(['app.test/*' => Http::response(['message' => 'x^^2: Unexpected "^"'], 422)]);
        $figure = ['v' => 1, 'kind' => 'graph', 'functions' => [['expr' => 'x^^2']]];

        $this->assertSame('x^^2: Unexpected "^"', FigureImages::invalid($figure));
        FigureImages::flushMemory();
        $this->assertSame('', FigureImages::html($figure));
    }

    public function test_without_a_renderer_exports_leave_figures_out_quietly(): void
    {
        Storage::fake('local');
        FigureImages::flushMemory();
        config(['services.figures.render_url' => null]);
        Http::fake();

        $this->assertSame('', FigureImages::html(FigureSpec::clean(self::GRAPH)));
        $this->assertNull(FigureImages::invalid(FigureSpec::clean(self::GRAPH)));
        Http::assertNothingSent();
    }

    public function test_generation_keeps_a_solid_and_drops_the_parts_it_does_not_use(): void
    {
        config([
            'features.figures' => true,
            'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
        $none = ['kind' => 'none', 'functions' => [], 'points' => [], 'lines' => [], 'solid' => ['shape' => 'none', 'dims' => array_fill_keys(['a', 'b', 'c', 'r', 'r2', 'h'], 0), 'labels' => array_fill_keys(['a', 'b', 'c', 'r', 'r2', 'h', 'd', 'l'], '')], 'alt' => ''];
        $solid = ['kind' => 'solid', 'functions' => [], 'points' => [], 'lines' => [], 'alt' => 'Silindr',
            'solid' => ['shape' => 'cylinder', 'dims' => ['a' => 0, 'b' => 0, 'c' => 0, 'r' => 3, 'r2' => 0, 'h' => 8], 'labels' => ['a' => '', 'b' => '', 'c' => '', 'r' => 'r = 3 sm', 'r2' => '', 'h' => 'h = 8 sm', 'd' => '', 'l' => '']]];
        $q = fn (array $figure) => ['type' => 'open', 'prompt' => 'Silindrin həcmini tapın.', 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => '72π', 'accept' => [], 'explanation' => '', 'bloom' => 'apply', 'difficulty' => 'easy', 'skill' => 'həcm', 'points' => 1, 'figure' => $figure];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q($solid), $q($none)]], JSON_UNESCAPED_UNICODE)]]]], 200)]);

        $questions = app(OpenRouterService::class)->generateQuestions(collect(), ['language' => 'Azerbaijani', 'counts' => ['open' => 2]])['questions'];

        $this->assertSame(['v' => 1, 'kind' => 'solid', 'shape' => 'cylinder', 'dims' => ['r' => 3, 'h' => 8], 'labels' => ['r' => 'r = 3 sm', 'h' => 'h = 8 sm'], 'alt' => 'Silindr'], $questions[0]['figure']);
        $this->assertNull($questions[1]['figure']);
        Http::assertSent(fn ($r) => str_contains((string) ($r['messages'][0]['content'] ?? ''), 'kind "solid"'));
    }

    public function test_a_reply_cut_off_mid_way_is_asked_for_once_more(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $q = ['type' => 'open', 'prompt' => 'Sual?', 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => 'Cavab', 'accept' => [], 'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy', 'skill' => 's', 'points' => 1];
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['content' => '{"language": "Azerbaijani", "questions": [{"type": "open", "prompt":'], 'finish_reason' => 'stop']]])
            ->push(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q]])]]]]);

        $questions = app(OpenRouterService::class)->generateQuestions(collect(), ['language' => 'Azerbaijani', 'counts' => ['open' => 1]])['questions'];

        $this->assertSame('Sual?', $questions[0]['prompt']);
        Http::assertSentCount(2);
    }

    public function test_a_plane_shape_is_kept_with_its_labels_and_trimmed(): void
    {
        $clean = FigureSpec::clean(['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 6, 'b' => 5, 'c' => 7, 'n' => 99],
            'vertices' => ['A', 'B', '<b>C</b>'], 'sides' => ['7 sm', '', '5 sm', '', ''], 'angles' => ['α'], 'points' => [[0, 0], [1, 'x'], [2, 2]]]);

        $this->assertSame(['a' => 6, 'b' => 5, 'c' => 7], $clean['dims']);
        $this->assertSame(['A', 'B', 'C'], $clean['vertices']);
        $this->assertSame(['7 sm', '', '5 sm'], $clean['sides']);
        $this->assertArrayNotHasKey('points', $clean);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>|null}> */
    public static function sideLabels(): array
    {
        $rt = ['kind' => 'shape', 'shape' => 'right_triangle', 'dims' => ['a' => 6, 'b' => 8], 'angles' => ['', '90°']];
        $tri = ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 12, 'b' => 5, 'c' => 13]];

        return [
            'numbers moved to their sides, "?" to the one left' => [$rt + ['sides' => ['6 sm', '?', '8 sm']], ['6 sm', '8 sm', '?']],
            'a swapped pair put back' => [$tri + ['sides' => ['12 sm', '13 sm', '5 sm']], ['13 sm', '12 sm', '5 sm']],
            'already right stays' => [$tri + ['sides' => ['13', '12', 'x']], ['13', '12', 'x']],
            'a number no side has drops the figure' => [$tri + ['sides' => ['20 sm']], null],
        ];
    }

    #[DataProvider('sideLabels')]
    public function test_generated_side_labels_agree_with_the_drawing(array $figure, ?array $sides): void
    {
        $result = FigureSpec::reconcileSideLabels(FigureSpec::clean($figure));

        $this->assertSame($sides, $result['sides'] ?? null);
    }

    public function test_figure_choices_stay_with_their_options_and_say_nothing_of_themselves(): void
    {
        config(['features.figures' => true, 'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $graph = fn (string $expr, string $slot) => ['slot' => $slot, 'kind' => 'graph', 'image_query' => '', 'functions' => [['expr' => $expr, 'label' => 'y='.$expr]], 'points' => [], 'lines' => [], 'alt' => ''];
        $q = ['type' => 'mcq', 'prompt' => 'Hansı qrafik y = x^2 funksiyasınındır?', 'passage' => '', 'options' => ['I', 'II', 'III', 'IV'], 'pairs' => [], 'answer' => 'III', 'accept' => [], 'explanation' => '', 'bloom' => 'understand', 'difficulty' => 'easy', 'skill' => 'qrafik', 'points' => 1,
            'figures' => [$graph('x', 'option_1'), $graph('-x', 'option_2'), $graph('x^2', 'option_3'), $graph('1/x', 'option_4'), $graph('x^2', 'answer')]];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q]])]]]])]);

        for ($run = 0; $run < 8; $run++) {
            $out = app(OpenRouterService::class)->generateQuestions(collect(), ['language' => 'Azerbaijani', 'counts' => ['mcq' => 1]])['questions'][0];

            // Wherever the right choice landed, its figure is the parabola, and captions read I, II, III, IV in order.
            $at = array_search($out['answer'], $out['options'], true);
            $this->assertSame('x^2', $out['option_figures'][$at]['functions'][0]['expr']);
            $this->assertSame(['I', 'II', 'III', 'IV'], $out['options']);
            // No choice names its own curve.
            foreach ($out['option_figures'] as $f) {
                $this->assertArrayNotHasKey('label', $f['functions'][0]);
            }
            $this->assertSame('y=x^2', $out['answer_figure']['functions'][0]['label']);
        }
    }

    public function test_saving_keeps_option_figures_aligned_and_the_quiz_never_sees_the_answer_figure(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'group_id' => $group = (string) Str::uuid(), 'title' => 'T', 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0]);
        $g = fn (string $e) => ['kind' => 'graph', 'functions' => [['expr' => $e]]];

        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [[
            'type' => 'mcq', 'prompt' => 'Hansı?', 'options' => ['I', '', 'II', 'III'], 'answer' => 'II', 'points' => 1,
            'option_figures' => [$g('x'), $g('-x'), $g('x^2'), null],
            'answer_figure' => $g('x^2'),
        ]]])->assertOk();

        $q = $set->fresh()->questions->first();
        $this->assertSame(['I', 'II', 'III'], $q->options);
        $this->assertSame(['x', 'x^2'], [$q->option_figures[0]['functions'][0]['expr'], $q->option_figures[1]['functions'][0]['expr']]);
        $this->assertNull($q->option_figures[2]);

        $quiz = Quiz::create(['user_id' => $teacher->id, 'group_id' => $group, 'title' => 'Q', 'code' => 'OPT123', 'is_open' => true, 'password_required' => false, 'show_results' => true]);
        $this->app['auth']->forgetGuards();
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Aysel'])->assertOk()->json('questions.0');
        $this->assertSame('x^2', $start['option_figures'][1]['functions'][0]['expr']);
        $this->assertArrayNotHasKey('answer_figure', $start);
        $this->assertStringNotContainsString('answer_figure', json_encode($start));
    }

    /** A refine where the model returns question 1 with the given figures. */
    private function refineWith(string $instruction, array $modelFigures, ?array $figure = null): Question
    {
        Storage::fake('local');
        config(['features.figures' => true, 'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'num_mcq' => 0, 'num_open' => 1, 'status' => 'processing', 'credits_spent' => 0]);
        $picture = FigurePictures::store($this->png(40, 30));
        $set->questions()->create(['type' => 'open', 'position' => 1, 'prompt' => 'Ürək nədir?', 'options' => [], 'answer' => 'Orqan', 'points' => 1,
            'figure' => $figure ?? FigureSpec::clean(['kind' => 'image'] + $picture + ['credit' => ['author' => 'A', 'license' => 'CC0']])]);
        $q = ['type' => 'open', 'prompt' => 'Ürək nədir?', 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => 'Orqan', 'accept' => [], 'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy', 'skill' => 's', 'points' => 1,
            'figures' => array_map(fn ($f) => $f === 'KEEP' ? ['slot' => 'question'] + OpenRouterService::figureForModel($set->questions->first()->figure) : $f, $modelFigures)];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q]])]]]])]);

        (new RefineExamJob($set->id, $instruction))->handle(app(OpenRouterService::class));

        return $set->fresh()->questions->first();
    }

    public function test_a_refine_returning_a_figure_unchanged_keeps_its_colours_and_sliders(): void
    {
        $graph = FigureSpec::clean(['kind' => 'graph', 'explore' => true, 'functions' => [['expr' => 'x^2'], ['expr' => 'a(x-b)^2']],
            'params' => [['name' => 'a', 'value' => 1, 'min' => -3, 'max' => 3], ['name' => 'b', 'value' => 0, 'min' => -2, 'max' => 2]],
            'areas' => [['fn' => 0, 'from' => 0, 'to' => 1, 'fill' => 'yellow']]]);

        $q = $this->refineWith('Sualı daha aydın yaz.', ['KEEP'], $graph);

        $this->assertSame($graph, $q->figure);
    }

    public function test_a_refine_keeps_a_picture_the_model_echoes_without_searching_again(): void
    {
        $q = $this->refineWith('Sualı daha aydın yaz.', ['KEEP']);

        $this->assertSame('image', $q->figure['kind']);
        $this->assertSame('A', $q->figure['credit']['author']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openverse'));
    }

    public function test_a_refine_about_figures_may_remove_one(): void
    {
        $q = $this->refineWith('Şəkli sil.', []);

        $this->assertNull($q->figure);
    }

    public function test_a_refine_that_says_nothing_of_figures_never_loses_one(): void
    {
        $q = $this->refineWith('Sualı daha aydın yaz.', []);

        $this->assertSame('image', $q->figure['kind']);
    }

    public function test_a_construction_in_a_special_position_is_saved_as_the_renderer_repaired_it(): void
    {
        config(['services.figures.render_url' => 'https://app.test/api/figure', 'services.figures.secret' => 's3cret']);
        $fig = fn (float $ax) => ['v' => 1, 'kind' => 'construction', 'objects' => [
            ['id' => 'A', 'type' => 'point', 'x' => $ax, 'y' => 5],
            ['id' => 'B', 'type' => 'point', 'x' => -4, 'y' => -2],
            ['id' => 'C', 'type' => 'point', 'x' => 4, 'y' => -2],
            ['id' => 'w', 'type' => 'circumcircle', 'refs' => ['A', 'B', 'C']],
        ]];
        Http::fake(['app.test/*' => Http::response(['figure' => $fig(0.6)], 200, ['X-Figure-Repaired' => '1'])]);

        $why = null;
        $saved = FigureImages::validated($fig(0), $why);

        $this->assertNull($why);
        $this->assertSame(0.6, $saved['objects'][0]['x']);
        Http::assertSent(fn ($r) => $r['strict'] === true);
    }

    public function test_point_names_are_read_from_the_problems_maths(): void
    {
        $this->assertSame(
            ['A', 'B', 'C', 'H', 'D', 'E', 'F', 'A1', "H'"],
            OpenRouterService::pointNames('Bir $ABC$ üçbucağında $H$ oturacaq, $D, E, F$ nöqtələri, $A_1$ və $H\'$; radius $R$, $\angle BAC = 40^\circ$, $\text{Sahə } S$'),
        );
        $this->assertSame(['P', 'T', 'A'], OpenRouterService::pointNames('$PT=12$ və $PA=8$ olarsa, $\sqrt{R^2 - \frac{a^2}{4}}$'));
        $this->assertSame(['A', 'B', 'C', 'H', 'D', 'M1'], OpenRouterService::pointNames('İxtiyari ABC üçbucağında hündürlüyün oturacağı H, digəri D-dir; M1 nöqtəsi. I və II fikirlərdən hansı doğrudur? Əgər Bu'));
    }

    public function test_a_construction_missing_named_points_is_completed_by_a_narrow_request(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.base_url' => 'https://ai.test/api/v1']);
        $p = fn ($id, $type, $refs = [], $x = 0, $y = 0, $hidden = false) => ['id' => $id, 'type' => $type, 'refs' => $refs, 'x' => $x, 'y' => $y, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => $hidden];
        $triangle = [$p('A', 'point', [], 1, 5), $p('B', 'point', [], -3, 0), $p('C', 'point', [], 5, 0), $p('BC', 'segment', ['B', 'C'])];
        $figure = OpenRouterService::figureFrom(['kind' => 'construction', 'objects' => $triangle]);
        $prompt = '$ABC$ üçbucağında $AH$ hündürlükdür. $BH$-ı tapın.';
        $this->assertSame(['H', 'AB', 'CA'], OpenRouterService::missingPoints($prompt, $figure));
        $this->assertSame([], OpenRouterService::missingPoints('$\\angle BAC = 40^\\circ$, $BC$ tərəfi', $figure));

        Http::fake(['ai.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['objects' => [...$triangle, $p('H', 'foot', ['A', 'BC']), $p('AH', 'segment', ['A', 'H'])]])]]]])]);
        $done = app(OpenRouterService::class)->completedConstruction($prompt, $figure);

        $this->assertSame(['A', 'B', 'C', 'BC', 'H', 'AH'], array_column($done['objects'], 'id'));
        Http::assertSent(fn ($r) => str_contains($r['messages'][1]['content'], 'It does not draw H, AB, CA.'));

        // Nothing missing: no request at all.
        Http::fake(fn () => throw new \RuntimeException('should not be called'));
        $this->assertSame($done, app(OpenRouterService::class)->completedConstruction($prompt, $done));
    }

    public function test_a_symmetric_starting_triangle_is_made_scalene_unless_the_problem_wants_it(): void
    {
        $fig = OpenRouterService::figureFrom(['kind' => 'construction', 'objects' => [
            ['id' => 'A', 'type' => 'point', 'refs' => [], 'x' => 0, 'y' => 5, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
            ['id' => 'B', 'type' => 'point', 'refs' => [], 'x' => -4, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
            ['id' => 'C', 'type' => 'point', 'refs' => [], 'x' => 4, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
        ]]);

        $this->assertEquals(1.6, OpenRouterService::scaleneConstruction('$ABC$ üçbucağında $AH$ hündürlükdür.', $fig)['objects'][0]['x']);
        $this->assertSame($fig, OpenRouterService::scaleneConstruction('Bərabəryanlı $ABC$ üçbucağında', $fig));
    }

    public function test_a_motion_graph_is_broken_lines_through_its_corners(): void
    {
        $model = ['kind' => 'graph', 'functions' => [], 'points' => [], 'lines' => [], 'xlabel' => 't, s', 'ylabel' => 'v, m/s', 'alt' => '',
            'segments' => [['points' => [['x' => 0, 'y' => 0], ['x' => 4, 'y' => 12], ['x' => 10, 'y' => 12], ['x' => 14, 'y' => 0]], 'label' => '']]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame([[0, 0], [4, 12], [10, 12], [14, 0]], $stored['segments'][0]['points']);
        $this->assertSame('v, m/s', $stored['ylabel']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));
        $this->assertNull(FigureSpec::clean(['kind' => 'graph', 'segments' => [['points' => [[1, 1]]]]]));
        // Given piece by piece, it is still one line.
        $pieces = FigureSpec::clean(['kind' => 'graph', 'segments' => [['points' => [[0, 0], [2, 4]]], ['points' => [[2, 4], [5, 4]]], ['points' => [[5, 4], [7, 0]], 'label' => 'II']]]);
        $this->assertSame([[0, 0], [2, 4], [5, 4]], $pieces['segments'][0]['points']);
        $this->assertCount(2, $pieces['segments']);
    }

    public function test_a_data_table_is_a_chart(): void
    {
        $model = ['kind' => 'chart', 'xlabel' => '', 'ylabel' => 'Ağciyər həcmi, l', 'alt' => 'Qruplar üzrə ağciyər həcmi',
            'chart' => ['type' => 'bar', 'categories' => ['Siqaret çəkməyənlər', 'Siqaret çəkənlər'], 'series' => [
                ['label' => 'Kişilər', 'values' => [4.8, 3.5]],
                ['label' => 'Qadınlar', 'values' => [3.6]],
            ]]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame('bar', $stored['chart']);
        $this->assertSame([3.6, null], $stored['series'][1]['values']);   // a gap, not a shifted value
        $this->assertArrayNotHasKey('xlabel', $stored);
        $again = OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']);
        $this->assertSame($stored, $again);
        $this->assertNull(FigureSpec::clean(['kind' => 'chart', 'categories' => ['a'], 'series' => [['values' => ['x']]]]));
    }

    public function test_a_shaded_part_of_a_whole_is_a_fraction(): void
    {
        $model = ['kind' => 'fraction', 'alt' => '8 bərabər hissəyə bölünmüş dairə, 3 hissəsi rənglənib',
            'fraction' => ['shape' => 'circle', 'parts' => 8, 'shaded' => 3, 'wholes' => 1]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame(['v' => 1, 'kind' => 'fraction', 'shape' => 'circle', 'parts' => 8, 'shaded' => 3, 'alt' => $model['alt']], $stored);
        // A refine gives it back as it was.
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));
        // 7/4: two strips of four.
        $this->assertSame(2, FigureSpec::clean(['kind' => 'fraction', 'shape' => 'bar', 'parts' => 4, 'shaded' => 7, 'wholes' => 2])['wholes']);
        $this->assertSame('bar', FigureSpec::clean(['kind' => 'fraction', 'shape' => 'star', 'parts' => 4, 'shaded' => 1])['shape']);
        $this->assertNull(FigureSpec::clean(['kind' => 'fraction', 'shape' => 'bar', 'parts' => 4, 'shaded' => 5]), 'more shaded than there is');
        $this->assertNull(FigureSpec::clean(['kind' => 'fraction', 'shape' => 'bar', 'parts' => 40, 'shaded' => 1]));
        $this->assertNull(OpenRouterService::figureFrom(['kind' => 'fraction', 'fraction' => ['shape' => 'none', 'parts' => 0, 'shaded' => 0, 'wholes' => 0]]));
    }

    #[DataProvider('figureReferences')]
    public function test_a_question_pointing_at_a_figure_is_recognised(string $prompt, bool $refers): void
    {
        $this->assertSame($refers, GenerateExamJob::refersToFigure($prompt));
    }

    public static function figureReferences(): array
    {
        return [
            ['Şəkildə ABC üçbucağı verilib.', true],
            ['Verilən diaqrama əsasən, hansı il artım ən sürətlidir?', true],
            ['Qrafikə əsasən cismin sürətini tapın.', true],
            ['Diaqramda bitki populyasiyasının böyüməsi göstərilmişdir.', true],
            ['Çertyojdakı bucağı tapın.', true],
            ['Hansı qrafik bərabərsürətli hərəkəti təsvir edir?', true],
            ['На графике показана зависимость скорости от времени.', true],
            ['Which graph shows y = x^2?', true],
            ['Cavabı bu şəkildə yazın: 3 sm.', false],
            ['Sürət-zaman qrafiki düz xətt olarsa, hərəkət hansı tipə aiddir?', false],
            ['Cədvəldə verilmiş məlumatlara əsasən: 2010 – 5, 2020 – 8.', false],
        ];
    }

    public function test_a_force_diagram_is_a_construction(): void
    {
        $o = fn ($id, $type, $refs = [], $x = 0, $y = 0, $value = 0, $label = '', $hidden = false, $arrow = false) => compact('id', 'type', 'refs', 'x', 'y', 'value', 'label', 'hidden', 'arrow') + ['dashed' => false];
        $stored = OpenRouterService::figureFrom(['kind' => 'construction', 'alt' => '', 'objects' => [
            $o('A', 'point', [], 0, 0), $o('B', 'point', [], 8, 0),
            $o('s', 'incline', ['A', 'B'], 0, 0, 30, '30°'),
            $o('P', 'glider', ['s'], 0, 0, 0.5, '', true),
            $o('m', 'body', ['P', 's'], 0, 0, 1.2, 'm'),
            $o('g', 'vector', ['P'], 0, -2.5, 0, 'mg'),
            $o('z', 'vector', ['P'], 0, 0, 0, 'nothing'),                    // no components: dropped
            $o('O', 'point', [], 10, 0), $o('L', 'lens', ['O'], 0, 0, -2), $o('F', 'focus', ['L'], 0, 0, 0),
            $o('r', 'ray', ['B', 'O'], 0, 0, 0, '', false, true),
        ]]);

        $this->assertSame(['A', 'B', 's', 'P', 'm', 'g', 'O', 'L', 'F', 'r'], array_column($stored['objects'], 'id'));
        $this->assertSame([0, -2.5], [$stored['objects'][5]['x'], $stored['objects'][5]['y']]);
        $this->assertSame(0, $stored['objects'][8]['value']);                // which focus, not "unused"
        $this->assertSame(-2, $stored['objects'][7]['value']);
        $this->assertSame(['arrow' => true], $stored['objects'][9]['style']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));
    }

    public function test_a_physics_scene_is_built_into_a_construction(): void
    {
        $slope = PhysicsScene::build(['scene' => 'incline', 'angle' => 30, 'angle_label' => 'α', 'body_label' => 'm', 'forces' => [
            ['label' => 'mg', 'direction' => 'down', 'size' => 0],
            ['label' => 'N', 'direction' => 'normal', 'size' => 2],
            ['label' => 'x', 'direction' => 'sideways', 'size' => 1],
        ]]);
        $this->assertSame('construction', $slope['kind']);
        $forces = array_values(array_filter($slope['objects'], fn ($o) => $o['type'] === 'vector'));
        $this->assertSame(['mg', 'N'], array_column($forces, 'label'));
        $this->assertEqualsWithDelta(-1, $forces[1]['x'], 0.001);             // perpendicular to a 30° slope: (−sin, cos)·2
        $this->assertEqualsWithDelta(1.732, $forces[1]['y'], 0.001);

        // A converging lens, f = 2, object at 5: the image at 10/3, inverted, shown only when asked.
        $lens = fn (bool $show) => PhysicsScene::build(['scene' => 'lens', 'lens' => 'converging', 'focal' => 2, 'distance' => 5, 'height' => 1.5, 'rays' => true, 'show_image' => $show]);
        $image = collect($lens(true)['objects'])->keyBy('id');
        $this->assertEqualsWithDelta(3.333, $image["B'"]['x'], 0.001);
        $this->assertEqualsWithDelta(-1.0, $image["B'"]['y'], 0.001);
        $this->assertFalse(collect($lens(false)['objects'])->contains('id', "B'"));
        $this->assertNull(PhysicsScene::build(['scene' => 'teleporter']));
    }

    public function test_a_circuit_is_its_parts(): void
    {
        $part = fn ($type, $label = '', $open = false) => compact('type', 'label', 'open');
        $model = ['kind' => 'circuit', 'alt' => '', 'circuit' => [
            'main' => [$part('battery', 'ε'), $part('switch', 'K', true), $part('ammeter'), $part('teleporter')],
            'branches' => [['parts' => [$part('resistor', 'R_1')]], ['parts' => [$part('lamp', 'L', true)]], ['parts' => []]],
            'meters' => [['across' => 'R_1', 'label' => '']],
        ]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame([['type' => 'battery', 'label' => 'ε'], ['type' => 'switch', 'label' => 'K', 'open' => true], ['type' => 'ammeter']], $stored['main']);
        $this->assertSame([[['type' => 'resistor', 'label' => 'R_1']], [['type' => 'lamp', 'label' => 'L']]], $stored['branches']);   // only a switch is open
        $this->assertSame([['across' => 'R_1']], $stored['meters']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));

        // TeX in labels becomes its characters before any limit; an "A" meter is an ammeter in series.
        $tex = OpenRouterService::figureFrom(['kind' => 'circuit', 'alt' => '', 'circuit' => [
            'main' => [$part('battery', 'U'), $part('resistor', 'R_1 = 2\\ \\Omega')], 'branches' => [],
            'meters' => [['across' => '', 'label' => 'A'], ['across' => 'R_1 = 2 Ω', 'label' => 'V']],
        ]]);
        $this->assertSame('R_1 = 2 Ω', $tex['main'][1]['label']);
        $this->assertSame('ammeter', $tex['main'][2]['type']);
        $this->assertSame([['across' => 'R_1 = 2 Ω']], $tex['meters']);
    }

    public function test_a_graph_may_have_parameters_students_slide(): void
    {
        $clean = FigureSpec::clean(['kind' => 'graph', 'explore' => true,
            'functions' => [['expr' => 'a(x-b)^2+c'], ['expr' => 'kx']],
            'params' => [['name' => 'a', 'value' => 9, 'min' => -3, 'max' => 3], ['name' => 'b', 'value' => 1, 'min' => -5, 'max' => 5], ['name' => 'c', 'value' => 0, 'min' => 0, 'max' => 2], ['name' => 'z', 'value' => 1, 'min' => 0, 'max' => 2]]]);

        $this->assertSame(['a(x-b)^2+c'], array_column($clean['functions'], 'expr'));   // k is no parameter here
        $this->assertSame(['a', 'b', 'c'], array_column($clean['params'], 'name'));      // z is no parameter letter
        $this->assertSame(3, $clean['params'][0]['value']);                              // kept in its range
        $this->assertTrue($clean['explore']);
        $this->assertArrayNotHasKey('explore', FigureSpec::clean(['kind' => 'graph', 'explore' => true, 'functions' => [['expr' => 'x^2']]]));
        $this->assertSame(['sinx'], array_column(FigureSpec::clean(['kind' => 'graph', 'functions' => [['expr' => 'sinx']]])['functions'], 'expr'));
        $this->assertTrue(FigureSpec::clean(['kind' => 'solid', 'shape' => 'cube', 'explore' => true])['explore']);
    }

    public function test_colours_and_shaded_areas_are_kept(): void
    {
        $graph = FigureSpec::clean(['kind' => 'graph', 'functions' => [['expr' => 'x+2'], ['expr' => 'x^2']],
            'areas' => [['fn' => 0, 'other' => 1, 'from' => -1, 'to' => 2, 'fill' => 'green'], ['fn' => 5, 'from' => 0, 'to' => 1], ['fn' => 0, 'from' => 3, 'to' => 1]]]);
        $this->assertSame([['fn' => 0, 'other' => 1, 'from' => -1, 'to' => 2, 'fill' => 'green']], $graph['areas']);
        $this->assertSame('none', FigureSpec::clean(['kind' => 'solid', 'shape' => 'cone', 'fill' => 'none'])['fill']);
        $this->assertArrayNotHasKey('fill', FigureSpec::clean(['kind' => 'shape', 'shape' => 'square', 'fill' => 'chartreuse']));

        // The model's areas: 1-based curves, 0 for the x-axis.
        $model = ['kind' => 'graph', 'functions' => [['expr' => 'x^2', 'label' => '']], 'points' => [], 'lines' => [], 'segments' => [], 'xlabel' => '', 'ylabel' => '', 'alt' => '',
            'areas' => [['function' => 1, 'other' => 0, 'from' => 0, 'to' => 2]]];
        $this->assertSame([['fn' => 0, 'from' => 0, 'to' => 2]], OpenRouterService::figureFrom($model)['areas']);
    }

    public function test_a_curve_typed_as_an_integral_keeps_its_limits(): void
    {
        $graph = FigureSpec::clean(['kind' => 'graph', 'functions' => [
            ['expr' => 'x^2', 'integral' => ['from' => 0, 'to' => 3.14159265]],
            ['expr' => '2x', 'integral' => ['from' => -1.5]],
            ['expr' => 'x', 'integral' => ['from' => 'pi', 'to' => 2]],
            ['expr' => 'x', 'integral' => ['from' => 0, 'to' => 'x', 'code' => 'evil']],
        ], 'areas' => [['fn' => 0, 'from' => 0, 'to' => 3.14159265]]]);

        $this->assertSame(['from' => 0, 'to' => 3.1416], $graph['functions'][0]['integral']);
        $this->assertSame(['from' => -1.5], $graph['functions'][1]['integral']);
        $this->assertArrayNotHasKey('integral', $graph['functions'][2]);
        $this->assertSame(['from' => 0], $graph['functions'][3]['integral']);
        $this->assertSame([['fn' => 0, 'from' => 0, 'to' => 3.1416]], $graph['areas']);
    }

    public function test_a_curve_may_use_another_and_its_derivative(): void
    {
        $graph = FigureSpec::clean(['kind' => 'graph', 'functions' => [
            ['expr' => 'x^3+4x^2-5x+3', 'label' => 'f(x)'],
            ['expr' => 'd/dx(y1)'],
            ['expr' => "y1'+f'"],
            ['expr' => 'd/dx (x^2)'],
            ['expr' => 'zz(y1)'],
            ['expr' => 'y1; drop table'],
        ]]);

        $this->assertSame(['x^3+4x^2-5x+3', 'd/dx(y1)', "y1'+f'", 'd/dx (x^2)'], array_column($graph['functions'], 'expr'));
    }

    public function test_a_question_pointing_at_a_table_is_recognised(): void
    {
        $this->assertTrue(GenerateExamJob::refersToTable('Aşağıdakı cədvəldə funksiyanın qiymətləri verilmişdir.'));
        $this->assertTrue(GenerateExamJob::refersToTable('Cədvələ əsasən törəməni tapın.'));
        $this->assertTrue(GenerateExamJob::refersToTable('Using the table below, find f(2).'));
        $this->assertFalse(GenerateExamJob::refersToTable('Mendeleyev cədvəli kim tərəfindən tərtib edilib?'));
    }

    public function test_a_curve_keeps_the_line_and_colour_chosen_for_it(): void
    {
        $clean = FigureSpec::clean(['kind' => 'graph', 'functions' => [
            ['expr' => 'x^2', 'line' => 'dotted', 'color' => 'black'],
            ['expr' => 'x', 'line' => 'wavy', 'color' => '#ff0000'],
        ], 'segments' => [['points' => [[0, 0], [1, 1]], 'line' => 'dashed', 'color' => 'red']]]);

        $this->assertSame(['expr' => 'x^2', 'line' => 'dotted', 'color' => 'black'], $clean['functions'][0]);
        $this->assertSame(['expr' => 'x'], $clean['functions'][1]);
        $this->assertSame('dashed', $clean['segments'][0]['line']);
        $this->assertSame('red', $clean['segments'][0]['color']);
    }

    public function test_physics_scenes_match_the_shared_fixtures_and_keep_their_settings(): void
    {
        // The same file as the frontend's lib/figures/fixtures/physics-scenes.json: both builders draw a scene alike.
        foreach (json_decode((string) file_get_contents(base_path('tests/fixtures/physics-scenes.json')), true) as $case) {
            $built = PhysicsScene::build($case['input']);
            $this->assertEquals($case['objects'], $built['objects'], $case['input']['scene']);
            $this->assertSame($case['input']['scene'], $built['scene']['scene']);
        }
        $this->assertNull(PhysicsScene::params(['scene' => 'volcano']));
        $this->assertSame(['scene' => 'incline', 'angle' => 70.0], PhysicsScene::params(['scene' => 'incline', 'angle' => 95, 'forces' => [['direction' => 'sideways']]]));
    }

    public function test_a_construction_keeps_only_what_is_built_from_earlier_objects(): void
    {
        $clean = FigureSpec::clean(['kind' => 'construction', 'objects' => [
            ['id' => 'A', 'type' => 'point', 'x' => 0, 'y' => 0],
            ['id' => 'B', 'type' => 'point', 'x' => 4, 'y' => 0],
            ['id' => 'C', 'type' => 'point', 'x' => 1, 'y' => 3],
            ['id' => 'w', 'type' => 'circumcircle', 'refs' => ['A', 'B', 'C'], 'label' => 'ω'],
            ['id' => 'X', 'type' => 'midpoint', 'refs' => ['A', 'Z']],          // Z never exists
            ['id' => 'Y', 'type' => 'midpoint', 'refs' => ['X', 'B']],          // built on the dropped X
            ['id' => 'A', 'type' => 'point', 'x' => 9, 'y' => 9],               // a second A
            ['id' => 'bad id', 'type' => 'point', 'x' => 1, 'y' => 1],
            ['id' => 'P', 'type' => 'teleport', 'refs' => []],
            ['id' => 'Q', 'type' => 'centroid', 'refs' => ['A', 'B']],          // needs three
            ['id' => 'k', 'type' => 'ticks', 'refs' => ['A', 'B'], 'value' => 2, 'style' => ['dashed' => true, 'evil' => 1]],
        ]]);

        $this->assertSame(['A', 'B', 'C', 'w', 'k'], array_column($clean['objects'], 'id'));
        $this->assertSame('ω', $clean['objects'][3]['label']);
        $this->assertSame(['dashed' => true], $clean['objects'][4]['style']);
        $this->assertNull(FigureSpec::clean(['kind' => 'construction', 'objects' => [['id' => 'k', 'type' => 'ticks', 'refs' => []]]]));
    }

    public function test_the_models_construction_is_stored_and_returned_the_same_way(): void
    {
        $model = ['kind' => 'construction', 'alt' => 'Üçbucaq və xaricinə çəkilmiş çevrə', 'objects' => [
            ['id' => 'A', 'type' => 'point', 'refs' => [], 'x' => 0, 'y' => 3, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
            ['id' => 'B', 'type' => 'point', 'refs' => [], 'x' => -2, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
            ['id' => 'C', 'type' => 'point', 'refs' => [], 'x' => 3, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
            ['id' => 'w', 'type' => 'circumcircle', 'refs' => ['A', 'B', 'C'], 'x' => 0, 'y' => 0, 'value' => 0, 'label' => 'ω', 'dashed' => false, 'hidden' => false],
            ['id' => 'BC', 'type' => 'line', 'refs' => ['B', 'C'], 'x' => 0, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => true],
            ['id' => 'P', 'type' => 'glider', 'refs' => ['w'], 'x' => 0, 'y' => 0, 'value' => 0, 'label' => '', 'dashed' => false, 'hidden' => false],
        ]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame('construction', $stored['kind']);
        $this->assertArrayNotHasKey('value', $stored['objects'][0]);        // 0 meant "unused"
        $this->assertSame(0, $stored['objects'][5]['value']);                // a glider's 0 is a place
        $this->assertSame(['hidden' => true], $stored['objects'][4]['style']);
        $this->assertArrayNotHasKey('label', $stored['objects'][0]);         // named by its id

        $again = OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']);
        $this->assertSame($stored, $again);
    }

    public function test_a_map_keeps_only_places_its_data_knows(): void
    {
        $clean = FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'detail' => 'regions', 'style' => 'blank', 'names' => 'yes',
            'numbered' => [['id' => 'AZ-SUS', 'n' => 1], ['id' => 'XX-1', 'n' => 2], ['id' => 'AZ-QAB', 'n' => 100]],
            'fills' => [['id' => 'AZ-SAK', 'fill' => 'red'], ['id' => 'AZ-SA', 'fill' => 'pink']],
            'markers' => [['lon' => 49.87, 'lat' => 40.41, 'label' => 'Bakı', 'kind' => 'capital'], ['lon' => 200, 'lat' => 0]],
        ]);

        $this->assertSame(['v' => 1, 'kind' => 'map', 'area' => 'AZ', 'detail' => 'regions', 'style' => 'blank',
            'fills' => [['id' => 'AZ-SAK', 'fill' => 'red']],
            'numbered' => [['id' => 'AZ-SUS', 'n' => 1]],
            'markers' => [['lon' => 49.87, 'lat' => 40.41, 'label' => 'Bakı', 'kind' => 'capital']],
        ], $clean);
        $this->assertNull(FigureSpec::clean(['kind' => 'map', 'area' => 'Atlantis']));
        // Regions only where the data has them: Malta's map is by countries.
        $this->assertArrayNotHasKey('detail', FigureSpec::clean(['kind' => 'map', 'area' => 'MT', 'detail' => 'regions']));
        // A country's regions are not a map of Europe's units.
        $this->assertArrayNotHasKey('fills', FigureSpec::clean(['kind' => 'map', 'area' => 'europe', 'fills' => [['id' => 'AZ-SAK', 'fill' => 'red']]]));
    }

    public function test_a_map_without_borders_keeps_that_and_borders_stay_on_by_default(): void
    {
        $this->assertFalse(FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'borders' => false])['borders']);
        $this->assertArrayNotHasKey('borders', FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'borders' => true]));
        $this->assertArrayNotHasKey('borders', FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'borders' => 'no']));

        $model = ['kind' => 'map', 'map' => ['area' => 'europe', 'detail' => 'countries', 'style' => 'blank', 'names' => false, 'highlight' => [],
            'numbered' => [], 'markers' => [], 'rivers' => false, 'lakes' => false, 'borders' => false, 'lang' => 'az']];
        $stored = OpenRouterService::figureFrom($model);
        $this->assertFalse($stored['borders']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));
        $this->assertArrayNotHasKey('borders', OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['borders' => true] + $model['map']]));
    }

    public function test_a_maps_capitals_keep_dots_or_names_and_nothing_else(): void
    {
        $this->assertSame('names', FigureSpec::clean(['kind' => 'map', 'area' => 'europe', 'capitals' => 'names'])['capitals']);
        $this->assertSame('dots', FigureSpec::clean(['kind' => 'map', 'area' => 'world', 'capitals' => 'dots'])['capitals']);
        foreach (['none', true, 'all', ['names'], null] as $bad) {
            $this->assertArrayNotHasKey('capitals', FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'capitals' => $bad]));
        }

        $model = ['kind' => 'map', 'map' => ['area' => 'europe', 'detail' => 'countries', 'style' => 'political', 'names' => false, 'highlight' => [],
            'numbered' => [], 'markers' => [], 'capitals' => 'dots', 'rivers' => false, 'lakes' => false, 'borders' => true, 'lang' => 'az']];
        $stored = OpenRouterService::figureFrom($model);
        $this->assertSame('dots', $stored['capitals']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));
        $this->assertArrayNotHasKey('capitals', OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['capitals' => 'none'] + $model['map']]));
    }

    public function test_a_maps_saved_view_is_kept_rounded_and_a_bad_one_dropped(): void
    {
        $view = FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'view' => ['lon' => 47.12321, 'lat' => 40.98765, 'k' => 0.333333, 'extra' => 1]])['view'];
        $this->assertSame(['lon' => 47.123, 'lat' => 40.988, 'k' => 0.33], $view);
        foreach ([['lon' => 200, 'lat' => 0, 'k' => 2], ['lon' => 47, 'lat' => 40, 'k' => 0.01], ['lon' => 47, 'lat' => 40, 'k' => 99], ['lon' => 'x', 'lat' => 40, 'k' => 2], 'whole'] as $bad) {
            $this->assertArrayNotHasKey('view', FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'view' => $bad]));
        }
        // The model never sees the view; a map it returns unchanged is the teacher's, view and all (RefineExamJob).
        $stored = FigureSpec::clean(['kind' => 'map', 'area' => 'AZ', 'view' => ['lon' => 47.5, 'lat' => 40.2, 'k' => 0.25]]);
        $this->assertArrayNotHasKey('view', OpenRouterService::figureForModel($stored)['map']);
    }

    public function test_the_models_map_names_places_and_they_are_matched_in_any_language(): void
    {
        $model = ['kind' => 'map', 'alt' => 'Azərbaycanın rayonları', 'map' => [
            'area' => 'Azərbaycan', 'detail' => 'regions', 'style' => 'blank', 'names' => false,
            'highlight' => [['place' => 'Şəki rayonu', 'color' => 'green'], ['place' => 'Narnia', 'color' => 'red']],
            'numbered' => [['place' => 'Шушинский район', 'n' => 1], ['place' => 'Lachin District', 'n' => 2], ['place' => 'qəbələ', 'n' => 3]],
            'markers' => [['label' => 'A', 'lon' => 47.17, 'lat' => 41.19, 'kind' => 'point']],
            'rivers' => true, 'lakes' => false, 'lang' => 'az',
        ]];

        $stored = OpenRouterService::figureFrom($model);

        $this->assertSame('AZ', $stored['area']);
        $this->assertSame([['id' => 'AZ-SAK', 'fill' => 'green']], $stored['fills']);    // the district, not the city of Şəki
        $this->assertSame([['id' => 'AZ-SUS', 'n' => 1], ['id' => 'AZ-LAC', 'n' => 2], ['id' => 'AZ-QAB', 'n' => 3]], $stored['numbered']);
        $this->assertTrue($stored['rivers']);
        $this->assertSame('az', $stored['lang']);
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored) + ['slot' => 'question']));

        $this->assertSame('europe', OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['area' => 'Avropa'] + $model['map']])['area']);

        // Azerbaijan's economic regions, by their names in either form.
        $economic = OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['area' => 'AZ', 'detail' => 'economic', 'highlight' => [],
            'numbered' => [['place' => 'Qarabağ', 'n' => 1], ['place' => 'Şərqi Zəngəzur iqtisadi rayonu', 'n' => 2], ['place' => 'Mil-Mughan Economic Region', 'n' => 3],
                ['place' => 'Naxçıvan Muxtar Respublikası iqtisadi rayonu', 'n' => 4]]] + $model['map']]);
        $this->assertSame('economic', $economic['detail']);
        $this->assertSame(['AZ-E-qarabag', 'AZ-E-serqi-zengezur', 'AZ-E-mil-mugan', 'AZ-E-naxcivan'], array_column($economic['numbered'], 'id'));
        $this->assertSame('RU', OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['area' => 'caucasus', 'detail' => 'countries', 'highlight' => [], 'markers' => [],
            'numbered' => [['place' => 'Rusiya Federasiyası', 'n' => 1]]] + $model['map']])['numbered'][0]['id']);
        $this->assertArrayNotHasKey('detail', FigureSpec::clean(['kind' => 'map', 'area' => 'TR', 'detail' => 'economic']));
        $this->assertNull(OpenRouterService::figureFrom(['kind' => 'map', 'map' => ['area' => 'Mordor'] + $model['map']]));
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }
}
