<?php

namespace Tests\Feature;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureSpec;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The statistics figure kind: cleaned, written by the model, and read by the answer checker. */
class StatsFigureTest extends TestCase
{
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
}
