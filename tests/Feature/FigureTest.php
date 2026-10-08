<?php

namespace Tests\Feature;

use App\Jobs\RefineExamJob;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Support\FigureImages;
use App\Support\FigureSpec;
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
    private function refineWith(string $instruction, array $modelFigures): Question
    {
        Storage::fake('local');
        config(['features.figures' => true, 'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'num_mcq' => 0, 'num_open' => 1, 'status' => 'processing', 'credits_spent' => 0]);
        $picture = FigurePictures::store($this->png(40, 30));
        $set->questions()->create(['type' => 'open', 'position' => 1, 'prompt' => 'Ürək nədir?', 'options' => [], 'answer' => 'Orqan', 'points' => 1,
            'figure' => FigureSpec::clean(['kind' => 'image'] + $picture + ['credit' => ['author' => 'A', 'license' => 'CC0']])]);
        $q = ['type' => 'open', 'prompt' => 'Ürək nədir?', 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => 'Orqan', 'accept' => [], 'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy', 'skill' => 's', 'points' => 1,
            'figures' => array_map(fn ($f) => $f === 'KEEP' ? ['slot' => 'question'] + OpenRouterService::figureForModel($set->questions->first()->figure) : $f, $modelFigures)];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q]])]]]])]);

        (new RefineExamJob($set->id, $instruction))->handle(app(OpenRouterService::class));

        return $set->fresh()->questions->first();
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

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }
}
