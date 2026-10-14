<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The statistics figure kind: cleaned, written by the model, and read by the answer checker. */
class StatsFigureTest extends TestCase
{
    use RefreshDatabase;

    private const SCORES = [13, 9, 18, 15, 14, 21, 7, 10, 11, 20, 5, 18, 37, 16, 17];

    public function test_a_stats_figure_keeps_only_its_data_and_known_flags(): void
    {
        $box = FigureSpec::clean(['kind' => 'stats', 'plot' => 'box', 'data' => [...self::SCORES, 'x'], 'show' => ['quartiles', 'bogus'], 'xlabel' => 'Bal']);
        $this->assertSame(['v' => 1, 'kind' => 'stats', 'plot' => 'box', 'data' => self::SCORES, 'show' => ['quartiles' => true], 'xlabel' => 'Bal'], $box);

        $normal = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'normal', 'params' => ['mu' => 70, 'sigma' => -3], 'shade' => ['mode' => 'between', 'a' => 62]]);
        $this->assertSame(['mu' => 70, 'sigma' => 1], $normal['params'], 'σ must be positive');
        $this->assertArrayNotHasKey('shade', $normal, 'a "between" shade needs both ends');

        $hist = FigureSpec::clean(['kind' => 'stats', 'plot' => 'histogram', 'freq' => ['from' => 140, 'width' => 10, 'counts' => [3, 7, 12.4, -2]]]);
        $this->assertSame(['from' => 140, 'width' => 10, 'counts' => [3, 7, 12, 0]], $hist['freq']);

        $this->assertNull(FigureSpec::clean(['kind' => 'stats', 'plot' => 'box', 'data' => []]));
        $this->assertNull(FigureSpec::clean(['kind' => 'stats', 'plot' => 'scatter', 'xy' => [[1, 2]]]));
        $this->assertNull(FigureSpec::clean(['kind' => 'stats', 'plot' => 'nonsense', 'data' => [1]]));
    }

    public function test_the_models_flat_stats_become_a_stored_figure_and_back(): void
    {
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'stats';
        $model['stats'] = array_merge($model['stats'], [
            'plot' => 'dist', 'dist' => 'normal', 'mu' => 100, 'sigma' => 15, 'shade' => 'right', 'shade_a' => 130, 'show' => ['sigma'],
        ]);
        $stored = OpenRouterService::figureFrom($model);
        $this->assertSame(['mode' => 'right', 'a' => 130], $stored['shade']);
        $this->assertSame(['sigma' => true], $stored['show']);

        $back = OpenRouterService::figureForModel($stored);
        $this->assertSame('stats', $back['kind']);
        $this->assertSame(130, $back['stats']['shade_a']);
        $this->assertSame(OpenRouterService::figureFrom($back), $stored, 'a refine returns an untouched figure as it was');

        $groups = OpenRouterService::figureFrom(['kind' => 'stats', 'xlabel' => 'Bal', 'stats' => array_merge($model['stats'], [
            'plot' => 'box', 'dist' => 'none', 'shade' => 'none', 'show' => [],
            'groups' => [['label' => '9A', 'data' => self::SCORES], ['label' => '9B', 'data' => [8, 12, 30]]],
        ])]);
        $this->assertSame('9B', $groups['groups'][1]['label']);
        $this->assertSame('Bal', $groups['xlabel']);
    }

    public function test_the_answer_checker_is_given_the_figures_data_and_facts(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = json_decode($request->data()['messages'][1]['content'], true);

            return Http::response(['choices' => [['message' => ['content' => json_encode(['solved' => [
                ['id' => 0, 'work' => 'Q3=18', 'answer' => 'B', 'also_correct' => [], 'confidence' => 'high', 'explanation' => ''],
            ], 'explained' => []])]]]]);
        });

        $q = [
            'type' => 'mcq', 'prompt' => 'Diaqrama görə 3-cü kvartil neçədir?', 'options' => ['15', '18', '21', '10'], 'answer' => '18',
            'explanation' => 'Yuxarı yarımhissənin medianı 18-dir.',
            'figure' => FigureSpec::clean(['kind' => 'stats', 'plot' => 'box', 'data' => self::SCORES]),
        ];
        $out = app(AnswerChecker::class)->check([$q], 'Azerbaijani', app(OpenRouterService::class));

        $item = $sent['solve'][0];
        $this->assertStringContainsString('box plot of the data 13, 9, 18', $item['figure']);
        $this->assertStringContainsString('Q3=18', $item['figure_facts']);
        $this->assertSame('18', $out[0]['answer']);
    }

    public function test_a_statistics_key_is_checked_against_the_figures_own_data(): void
    {
        $checker = app(AnswerChecker::class);
        $box = FigureSpec::clean(['kind' => 'stats', 'plot' => 'box', 'data' => range(10, 22), 'show' => ['quartiles']]);
        $q = ['type' => 'mcq', 'prompt' => 'Diaqrama görə kvartillərarası dəyişməni (IQR) tapın.', 'figure' => $box, 'meta' => []];

        // Production, set 183: the data gives IQR = 7, the key said 8 and no option was 7 → replaced.
        $wrong = $checker->checkStats($q + ['options' => ['10', '12', '8', '6'], 'answer' => '8']);
        $this->assertTrue($wrong['meta']['stats_wrong']);
        $this->assertArrayNotHasKey('show', $wrong['figure'], 'the box no longer writes its quartiles: they are the answer');

        // An option with the right value takes the key.
        $moved = $checker->checkStats($q + ['options' => ['10', '7', '8', '6'], 'answer' => '8'], $note);
        $this->assertSame('7', $moved['answer']);
        $this->assertTrue($moved['meta']['key_fixed']);
        $this->assertStringContainsString('iqr = 7', $note);

        // A right key is left alone and spared the model's second look.
        $right = $checker->checkStats($q + ['options' => ['10', '7', '8', '6'], 'answer' => '7']);
        $this->assertSame('stats', $right['meta']['verified']);

        // A share of a normal curve: "about 95%" for 95.45% is right, and the bands that print it go.
        $normal = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'normal', 'params' => ['mu' => 70, 'sigma' => 5], 'shade' => ['mode' => 'between', 'a' => 60, 'b' => 80], 'show' => ['rule', 'sigma']]);
        $share = $checker->checkStats(['type' => 'mcq', 'prompt' => 'Ortalama 70, standart kənarlaşma 5-dir. Şagirdlərin neçə faizi 60 ilə 80 arasındadır?', 'options' => ['68%', '95%', '99.7%', '50%'], 'answer' => '95%', 'figure' => $normal, 'meta' => []]);
        $this->assertSame('stats', $share['meta']['verified']);
        $this->assertSame(['sigma' => true], $share['figure']['show']);
    }

    // ---- found in a real generated test (local set 188) ----

    public function test_a_question_the_check_verified_can_still_be_saved(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_COMPLETED]);
        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [[
            'type' => 'mcq', 'prompt' => 'Median?', 'options' => ['15', '16'], 'answer' => '15', 'points' => 1,
            'figure' => ['kind' => 'stats', 'plot' => 'box', 'data' => self::SCORES],
            'meta' => ['verified' => 'stats', 'key_fixed' => true, 'stats_wrong' => false],
        ]]])->assertOk();
        $this->assertSame('stats', $set->questions()->first()->meta['verified']);
    }

    public function test_statements_about_a_box_plot_are_checked_one_by_one(): void
    {
        $checker = app(AnswerChecker::class);
        $box = ['kind' => 'stats', 'plot' => 'box', 'groups' => [['label' => 'Məlumat', 'data' => [5, 8, 10, 12, 15, 18, 20, 22, 25, 30]]], 'show' => ['quartiles' => true]];
        $options = [
            'Məlumatların ən kiçik qiyməti 5, ən böyük qiyməti isə 30-dur.',
            'Məlumatların dörddəbir intervalı (IQR) təxminən 10-dur.',
            'Məlumatların medianı təxminən 15-dir.',
            'Məlumatlar sola meyllidir.',
        ];
        // Median 16.5 and IQR 12: two options are false, so "which is not true?" has no one answer.
        $q = $checker->checkStats(['type' => 'mcq', 'prompt' => 'Verilən qutu-qulp diaqramına əsasən, aşağıdakı ifadələrdən hansı doğru deyil?', 'options' => $options, 'answer' => $options[3], 'figure' => $box, 'meta' => []]);
        $this->assertTrue($q['meta']['stats_wrong']);

        // One false statement, the key elsewhere: the key moves to it.
        $options[1] = 'Məlumatların dörddəbir intervalı (IQR) 12-dir.';
        $options[2] = 'Məlumatların medianı 20-dir.';
        $q = $checker->checkStats(['type' => 'mcq', 'prompt' => 'Hansı ifadə doğru deyil?', 'options' => [$options[0], $options[1], $options[2]], 'answer' => $options[0], 'figure' => $box, 'meta' => []], $note);
        $this->assertSame($options[2], $q['answer']);
        $this->assertSame('stats', $q['meta']['verified']);
        $this->assertNotNull($note);
    }

    public function test_an_ordering_of_mean_median_and_mode_is_checked_against_numbers_in_the_text(): void
    {
        $options = ['Median < Ədədi orta < Moda', 'Ədədi orta < Median < Moda', 'Ədədi orta = Median = Moda', 'Ədədi orta > Median > Moda'];
        $prompt = 'Ədədi orta, median və moda arasındakı münasibəti müəyyənləşdirin: 5, 8, 8, 10, 12, 15, 18, 20, 20, 20, 25.';
        $q = app(AnswerChecker::class)->checkStats(['type' => 'mcq', 'prompt' => $prompt, 'options' => $options, 'answer' => $options[0], 'meta' => []]);
        $this->assertSame($options[1], $q['answer'], 'mean 14.6 < median 15 < mode 20');
        $this->assertArrayNotHasKey('figure', $q);
    }

    public function test_a_blank_asking_sigma_of_numbers_in_the_text_gets_the_books_value(): void
    {
        $q = app(AnswerChecker::class)->checkStats(['type' => 'fill_blank', 'prompt' => 'Verilmiş {10, 12, 14, 16, 18} məlumatlar toplusu üçün standart meyil _____-dir.', 'options' => [], 'answer' => '3.16',
            'meta' => ['accept' => ['3.16', '3,16'], 'check_key' => true, 'key_suggestion' => '$2\\sqrt{2}$']], $note);
        $this->assertSame('2.83', $q['answer'], 'σ divides by n: √8, not the sample 3.16');
        $this->assertSame(['2.83', '2,83'], $q['meta']['accept']);
        $this->assertArrayNotHasKey('check_key', $q['meta']);
        $this->assertSame('stats', $q['meta']['verified']);
    }

    public function test_numbers_in_the_text_are_read_as_data_only_when_listed(): void
    {
        $this->assertSame([10.0, 12.0, 14.0, 16.0, 18.0], \App\Support\StatsMath::dataIn('Verilmiş {10, 12, 14, 16, 18} toplusu'));
        $this->assertSame([4.5, 6.0, 7.25, 9.0], \App\Support\StatsMath::dataIn('Qiymətlər: 4,5; 6; 7,25; 9'));
        $this->assertNull(\App\Support\StatsMath::dataIn('Orta qiyməti 70 və standart meyili 5 olan normal paylanma, 65 ilə 75 arası'));
    }

    public function test_a_shape_figure_is_left_off_a_matching_question_and_a_curve_has_no_y_name(): void
    {
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'stats';
        $model['stats'] = array_merge($model['stats'], ['plot' => 'dist', 'dist' => 'skew', 'shape' => 'right', 'skew_strength' => 'strong', 'marks_at' => [['mark' => 'mode', 'value' => 40], ['mark' => 'mean', 'value' => 50]]]);
        $model['ylabel'] = 'Tezlik';

        $shape = OpenRouterService::figureFrom($model);
        $this->assertSame(['shape' => 'right', 'strength' => 'strong', 'at' => ['mode' => 40, 'mean' => 50]], $shape['params']);
        $this->assertArrayNotHasKey('ylabel', $shape);

        $normalize = new \ReflectionMethod(OpenRouterService::class, 'normalizeQuestions');
        [$matching, $mcq] = $normalize->invoke(app(OpenRouterService::class), [
            ['type' => 'matching', 'prompt' => 'Formaları birləşdirin.', 'pairs' => [['l' => 'Sağa meylli', 'r' => 'Mo < Me < x̄'], ['l' => 'Simmetrik', 'r' => 'Mo = Me = x̄']], 'figure' => $model],
            ['type' => 'mcq', 'prompt' => 'Bu paylanma hansı formadadır?', 'options' => ['Sağa meylli', 'Sola meylli'], 'answer' => 'Sağa meylli', 'figure' => $model],
        ]);
        $this->assertNull($matching['figure']);
        $this->assertSame('skew', $mcq['figure']['dist']);
    }

    public function test_a_question_comparing_two_displays_over_one_drawing_is_replaced(): void
    {
        $curve = ['kind' => 'stats', 'plot' => 'dist', 'dist' => 'normal', 'params' => ['mu' => 50, 'sigma' => 5]];
        $q = app(AnswerChecker::class)->checkStats(['type' => 'mcq', 'prompt' => 'Aşağıda verilmiş iki histoqramdan hansının standart meyli daha böyükdür?', 'options' => ['A histoqramı', 'B histoqramı'], 'answer' => 'A histoqramı', 'figure' => $curve, 'meta' => []]);
        $this->assertTrue($q['meta']['stats_wrong']);

        $groups = ['kind' => 'stats', 'plot' => 'box', 'groups' => [['label' => 'A', 'data' => [1, 2, 3, 4, 5]], ['label' => 'B', 'data' => [1, 3, 5, 7, 9]]]];
        $q = app(AnswerChecker::class)->checkStats(['type' => 'mcq', 'prompt' => 'İki qrafikdən hansında yayılma böyükdür?', 'options' => ['A', 'B'], 'answer' => 'B', 'figure' => $groups, 'meta' => []]);
        $this->assertArrayNotHasKey('stats_wrong', $q['meta']);
    }

    public function test_release_2_distributions_are_kept_and_round_trip_through_the_model(): void
    {
        $bin = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'binomial', 'params' => ['n' => 10, 'p' => 0.5, 'df' => 3, 'level' => 0.05],
            'shade' => ['mode' => 'points', 'k' => [3, '3', 4]], 'overlay' => [['dist' => 'normal'], ['dist' => 'skew'], ['dist' => 'normal']], 'cumulative' => true, 'show' => ['values', 'critical']]);
        $this->assertSame('binomial', $bin['dist']);
        $this->assertSame(['n' => 10, 'p' => 0.5, 'level' => 0.05], $bin['params'], 'only its own parameters');
        $this->assertSame(['mode' => 'points', 'k' => [3, 4]], $bin['shade']);
        $this->assertSame([['dist' => 'normal'], ['dist' => 'binomial'], ], array_slice($bin['overlay'], 0, 2), 'a skew overlay falls back to the figure\'s own distribution');
        $this->assertTrue($bin['cumulative']);
        $this->assertSame(['values' => true, 'critical' => true], $bin['show']);
        // Points are for discrete distributions only; parameters are clamped.
        $t = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 't', 'params' => ['df' => 5000], 'shade' => ['mode' => 'points', 'k' => [1]]]);
        $this->assertSame(['df' => 1000], $t['params']);
        $this->assertArrayNotHasKey('shade', $t);

        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'stats';
        $model['stats'] = array_merge($model['stats'], [
            'plot' => 'dist', 'dist' => 'chi2', 'dist_params' => array_merge($model['stats']['dist_params'], ['df' => 5, 'level' => 0.05]),
            'shade' => 'none', 'show' => ['area'], 'normal_overlay' => false, 'cumulative' => false,
        ]);
        $stored = OpenRouterService::figureFrom($model);
        $this->assertSame(['df' => 5, 'level' => 0.05], $stored['params']);
        $this->assertSame(OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored)), $stored, 'a refine returns it as it was');
        $schema = (new \ReflectionClassConstant(OpenRouterService::class, 'FIGURE_SCHEMA'))->getValue()['properties']['stats']['properties']['dist']['enum'] ?? null;
        $this->assertSame(array_merge(['none'], FigureSpec::STATS_DISTS), $schema, 'the model can name every distribution we draw');
    }

    public function test_a_distribution_key_is_computed(): void
    {
        $checker = app(AnswerChecker::class);
        $bin = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'binomial', 'params' => ['n' => 10, 'p' => 0.5], 'shade' => ['mode' => 'points', 'k' => [3]], 'show' => ['values', 'area']]);
        $q = ['type' => 'mcq', 'prompt' => 'Qrafikdəki binomial paylanmaya görə P(X = 3) ehtimalını tapın.', 'figure' => $bin, 'meta' => []];
        $moved = $checker->checkStats($q + ['options' => ['0,1250', '0,1172', '0,2051', '0,0439'], 'answer' => '0,1250']);
        $this->assertSame('0,1172', $moved['answer'], 'four digits: 0,1250 is not 0,1172');
        $this->assertArrayNotHasKey('show', $moved['figure'], 'the bars no longer write the asked probability');

        $t = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 't', 'params' => ['df' => 10, 'level' => 0.05], 'show' => ['critical']]);
        $q = ['type' => 'mcq', 'prompt' => 'α = 0,05 üçün ikitərəfli kritik qiyməti tapın.', 'figure' => $t, 'meta' => []];
        $this->assertSame('2,228', $checker->checkStats($q + ['options' => ['2,262', '2,228', '1,812', '1,96'], 'answer' => '2,262'])['answer']);
        $this->assertTrue($checker->checkStats($q + ['options' => ['2,262', '1,812', '1,96'], 'answer' => '2,262'])['meta']['stats_wrong']);

        // Production-like (local set 198): the normal curve printed ±1.96 in its shading and its labels.
        $z = FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'normal', 'axis' => 'z', 'params' => ['mu' => 0, 'sigma' => 1, 'level' => 0.05], 'shade' => ['mode' => 'tails', 'a' => -1.96, 'b' => 1.96], 'show' => ['critical']]);
        $zq = $checker->checkStats(['type' => 'mcq', 'prompt' => 'α = 0.05 olduqda iki tərəfli test üçün kritik $z$-qiymətləri hansılardır?', 'options' => ['$-1.645$ və $1.645$', '$-1.96$ və $1.96$'], 'answer' => '$-1.96$ və $1.96$', 'figure' => $z, 'meta' => []]);
        $this->assertArrayNotHasKey('shade', $zq['figure']);
        $this->assertArrayNotHasKey('show', $zq['figure']);
        $this->assertSame('stats', $zq['meta']['verified'] ?? null);

        $blank = $checker->checkStats(['type' => 'fill_blank', 'prompt' => 'Puasson paylanması üçün P(X ≤ 2) ehtimalı ____-dir.', 'options' => [], 'answer' => '0,5',
            'figure' => FigureSpec::clean(['kind' => 'stats', 'plot' => 'dist', 'dist' => 'poisson', 'params' => ['lambda' => 3], 'shade' => ['mode' => 'left', 'a' => 2]]), 'meta' => []]);
        $this->assertSame('0.4232', $blank['answer']);

        $mean = $checker->checkStats(['type' => 'mcq', 'prompt' => 'Bu binomial paylanmanın riyazi gözləntisini tapın.', 'options' => ['5', '2,5', '10'], 'answer' => '2,5', 'figure' => $bin, 'meta' => []]);
        $this->assertSame('5', $mean['answer']);
    }

    public function test_a_pie_slice_keeps_its_colour_and_pattern(): void
    {
        $pie = FigureSpec::clean(['kind' => 'stats', 'plot' => 'pie', 'cats' => [['label' => 'A', 'value' => 3, 'color' => 'teal', 'pattern' => 'dots'], ['label' => 'B', 'value' => 5, 'color' => 'pink', 'pattern' => 'zigzag']], 'show' => ['values', 'degrees']]);
        $this->assertSame(['label' => 'A', 'value' => 3, 'color' => 'teal', 'pattern' => 'dots'], $pie['cats'][0]);
        $this->assertSame(['label' => 'B', 'value' => 5], $pie['cats'][1], 'unknown looks are dropped');
        $this->assertSame(['values' => true, 'degrees' => true], $pie['show']);
    }

    public function test_looks_are_kept_on_every_element_and_unknown_ones_dropped(): void
    {
        $scatter = FigureSpec::clean(['kind' => 'stats', 'plot' => 'scatter', 'trendLook' => ['line' => 'dotted'], 'show' => ['trend'],
            'series' => [['label' => '9A', 'points' => [[1, 2], [2, 3]], 'look' => ['color' => 'red', 'marker' => 'triangle', 'line' => 'dashed', 'size' => 9]], ['points' => [[1, 4]], 'look' => ['marker' => 'heart']]]]);
        $this->assertSame(['color' => 'red', 'marker' => 'triangle', 'line' => 'dashed'], $scatter['series'][0]['look']);
        $this->assertArrayNotHasKey('look', $scatter['series'][1], 'an unknown marker is dropped');
        $this->assertSame(['line' => 'dotted'], $scatter['trendLook']);
        $this->assertArrayNotHasKey('xy', $scatter);

        $chart = FigureSpec::clean(['kind' => 'chart', 'chart' => 'bar', 'categories' => ['A', 'B'], 'show' => ['values' => true],
            'series' => [['label' => 'x', 'values' => [1, 2], 'look' => ['color' => 'teal', 'pattern' => 'dots']]]]);
        $this->assertSame(['color' => 'teal', 'pattern' => 'dots'], $chart['series'][0]['look']);
        $this->assertSame(['values' => true], $chart['show']);

        $box = FigureSpec::clean(['kind' => 'stats', 'plot' => 'box', 'look' => ['color' => 'green'], 'groups' => [['label' => 'A', 'data' => [1, 2, 3], 'look' => ['pattern' => 'solid']]]]);
        $this->assertSame(['pattern' => 'solid'], $box['groups'][0]['look']);
        $this->assertSame(['color' => 'green'], $box['look']);

        $plain = FigureSpec::clean(['kind' => 'stats', 'plot' => 'scatter', 'xy' => [[1, 2], [2, 3]]]);
        $this->assertSame([[1, 2], [2, 3]], $plain['xy'], 'an old scatter is unchanged');
        $this->assertArrayNotHasKey('look', $plain);
    }

    public function test_graph_curves_and_points_keep_their_looks(): void
    {
        $g = FigureSpec::clean(['kind' => 'graph', 'functions' => [['expr' => 'x^2', 'color' => 'teal', 'line' => 'dashdot']], 'points' => [['x' => 1, 'y' => 1, 'color' => 'red', 'marker' => 'star'], ['x' => 2, 'y' => 4, 'marker' => 'none']]]);
        $this->assertSame('teal', $g['functions'][0]['color']);
        $this->assertSame('dashdot', $g['functions'][0]['line']);
        $this->assertSame(['x' => 1, 'y' => 1, 'color' => 'red', 'marker' => 'star'], $g['points'][0]);
        $this->assertSame(['x' => 2, 'y' => 4], $g['points'][1], 'a point is never invisible');
    }

    public function test_physics_forces_keep_their_colour_and_the_body_its_fill(): void
    {
        $fig = FigureSpec::clean(['kind' => 'construction', 'objects' => [
            ['id' => 'A', 'type' => 'point', 'x' => 0, 'y' => 0],
            ['id' => 'f1', 'type' => 'vector', 'refs' => ['A'], 'x' => 0, 'y' => -2, 'label' => 'mg', 'style' => ['color' => 'red']],
            ['id' => 'f2', 'type' => 'vector', 'refs' => ['A'], 'x' => 1, 'y' => 0, 'style' => ['color' => 'neon']],
        ], 'scene' => ['scene' => 'floor', 'body_fill' => 'yellow', 'forces' => [['label' => 'mg', 'direction' => 'down', 'color' => 'red'], ['label' => 'F', 'direction' => 'right', 'color' => 'neon']]]]);
        $this->assertSame(['color' => 'red'], $fig['objects'][1]['style']);
        $this->assertArrayNotHasKey('style', $fig['objects'][2], 'an unknown colour is dropped');
        $this->assertSame('red', $fig['scene']['forces'][0]['color']);
        $this->assertArrayNotHasKey('color', $fig['scene']['forces'][1]);
        $this->assertSame('yellow', $fig['scene']['body_fill']);
    }
}
