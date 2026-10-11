<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\OpenRouterService;
use App\Support\FigureMarks;
use App\Support\FigureSpec;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A question never names a mark its figure lacks ("1 rəqəmi ilə qeyd
 * olunmuş ərazi" on a map with no 1): the figure is drawn again once, told
 * what is missing, else the question goes and the mix is topped up. And a
 * triangle with a height carries its base and height where the text says.
 */
class FigureMarksTest extends TestCase
{
    use RefreshDatabase;

    private const MAP_PROMPT = 'Verilmiş xəritə parçasına əsasən, 1 rəqəmi ilə qeyd olunmuş ərazinin relyefini təsvir edin.';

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

    public function test_the_marks_a_prompt_points_at_are_found_in_any_language(): void
    {
        $this->assertSame(['1'], FigureMarks::referenced(self::MAP_PROMPT));
        $this->assertSame(['1', '2'], FigureMarks::referenced('1 və 2 rəqəmləri ilə işarələnmiş çayları adlandırın.'));
        $this->assertSame(['A'], FigureMarks::referenced('Xəritədə A hərfi ilə göstərilən şəhər hansıdır?'));
        $this->assertSame(['3'], FigureMarks::referenced('3 nömrəli ərazidə hansı iqlim tipi var?'));
        $this->assertSame(['2'], FigureMarks::referenced('Какая страна отмечена на карте цифрой 2?'));
        $this->assertSame(['4'], FigureMarks::referenced('Регион под номером 4 – это…'));
        $this->assertSame(['B'], FigureMarks::referenced('Name the city marked B on the map.'));
        $this->assertSame(['M'], FigureMarks::referenced('$ABC$ üçbucağında $M$ nöqtəsi $BC$ tərəfinin ortasıdır.'));

        // Digits of a number, lengths and a point the student must find are not marks.
        $this->assertSame([], FigureMarks::referenced('2 rəqəmli ədədlərin neçəsi 5 rəqəmi ilə bitir?'));
        $this->assertSame([], FigureMarks::referenced('Şəkildə AB = 5 sm göstərilib. Perimetri tapın.'));
        $this->assertSame([], FigureMarks::referenced('AB tərəfi üzərində elə M nöqtəsi tapın ki, AM = MB olsun.'));
        $this->assertSame([], FigureMarks::referenced('Сколько чисел оканчивается цифрой 5?'));
    }

    public function test_a_map_shows_a_mark_by_a_numbered_region_or_a_marker(): void
    {
        $bare = ['kind' => 'map', 'area' => 'AZ', 'detail' => 'economic', 'style' => 'physical'];
        $this->assertSame(['1'], FigureMarks::missing(self::MAP_PROMPT, $bare));
        $this->assertSame([], FigureMarks::missing(self::MAP_PROMPT, $bare + ['numbered' => [['id' => 'AZ-E-lenkeran', 'n' => 1]]]));
        $this->assertSame([], FigureMarks::missing(self::MAP_PROMPT, $bare + ['markers' => [['lon' => 48.8, 'lat' => 38.7, 'label' => '1', 'kind' => 'point']]]));
        // The same number on several places points at none of them.
        $twice = ['lon' => 47, 'lat' => 40, 'label' => '1', 'kind' => 'point'];
        $this->assertSame(['1'], FigureMarks::missing(self::MAP_PROMPT, $bare + ['markers' => [$twice, ['lon' => 48, 'lat' => 41] + $twice]]));
        // A photo cannot be read: left alone. No figure and no talk of one: nothing to hold it to.
        $this->assertSame([], FigureMarks::missing(self::MAP_PROMPT, ['kind' => 'image', 'file' => 'x.jpg']));
        $this->assertSame([], FigureMarks::missing('1 rəqəmi ilə qeyd olunmuş sözü tapın.', null));
        // A construction names its points by id; a shape by its corners.
        $construction = ['kind' => 'construction', 'objects' => [['id' => 'A', 'type' => 'point'], ['id' => 'B', 'type' => 'point'], ['id' => 'p1', 'type' => 'point', 'label' => 'M']]];
        $this->assertSame([], FigureMarks::missing('M nöqtəsi AB-nin ortasıdır.', $construction));
        $this->assertSame(['D'], FigureMarks::missing('$D$ nöqtəsi $BC$ tərəfi üzərindədir.', ['kind' => 'shape', 'shape' => 'triangle']));
    }

    private static function reply(array $content): PromiseInterface
    {
        return Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => json_encode($content, JSON_UNESCAPED_UNICODE)]]]]);
    }

    private static function map(array $markers): array
    {
        return [
            'slot' => 'question', 'kind' => 'map', 'image_query' => '', 'objects' => [], 'functions' => [], 'areas' => [],
            'segments' => [], 'points' => [], 'lines' => [], 'xlabel' => '', 'ylabel' => '', 'solid' => [], 'shape' => [], 'chart' => [],
            'physics' => [], 'circuit' => [], 'fraction' => [],
            'map' => ['area' => 'AZ', 'detail' => 'economic', 'style' => 'physical', 'names' => false, 'highlight' => [], 'numbered' => [],
                'markers' => $markers, 'rivers' => true, 'lakes' => false, 'borders' => true, 'lang' => 'az'],
            'alt' => 'Azərbaycanın relyef xəritəsi',
        ];
    }

    private static function question(string $prompt, array $figures): array
    {
        return [
            'type' => 'mcq', 'prompt' => $prompt, 'passage' => '', 'pairs' => [], 'accept' => [],
            'options' => ['Dağlıq', 'Düzən', 'Yayla', 'Çökəklik'], 'answer' => 'Dağlıq', 'explanation' => 'Talış dağları.',
            'bloom' => 'apply', 'difficulty' => 'medium', 'skill' => 'xəritə', 'points' => 1, 'figures' => $figures,
        ];
    }

    /**
     * The exam comes back with the map question and its map without a 1;
     * asked again, the figure has the marker ($repaired) or still not.
     */
    private function generate(bool $repaired): QuestionSet
    {
        $marker = [['label' => '1', 'lon' => 48.85, 'lat' => 38.75, 'kind' => 'point']];
        $exams = 0;
        Http::fake(function (Request $request) use ($repaired, $marker, &$exams) {
            $data = $request->data();
            $name = (string) ($data['response_format']['json_schema']['name'] ?? '');
            $this->sent[] = ['kind' => $name, 'data' => $data];

            return match ($name) {
                'exam_outline' => self::reply(['items' => []]),
                'question_figure' => self::reply(['figure' => self::map($repaired ? $marker : [])]),
                'key_check' => self::reply(['solved' => [], 'explained' => []]),
                default => self::reply(['language' => 'Azerbaijani', 'questions' => $exams++ === 0
                    ? [self::question(self::MAP_PROMPT, [self::map([])]), self::question('Kür çayı hansı dənizə tökülür?', [])]
                    : [self::question('Talış dağları hansı iqtisadi rayondadır?', [])]]),
            };
        });
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Azərbaycanın relyefi', 'subject' => 'Coğrafiya', 'grade' => 8,
            'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_PROCESSING, 'num_mcq' => 2, 'num_open' => 0,
            'blueprint' => ['counts' => ['mcq' => 2]], 'credits_spent' => 0,
        ]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        return $set->refresh();
    }

    public function test_a_map_question_without_its_marker_gets_the_map_drawn_again_with_it(): void
    {
        $set = $this->generate(repaired: true);

        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $q = $set->questions()->where('prompt', self::MAP_PROMPT)->first();
        $this->assertNotNull($q);
        $this->assertSame('1', $q->figure['markers'][0]['label']);
        // The figure-only call was told what is missing and shown the map so far.
        $ask = collect($this->sent)->firstWhere('kind', 'question_figure')['data']['messages'][1]['content'];
        $this->assertStringContainsString('points at 1 on its figure', $ask);
        $this->assertStringContainsString('The figure so far', $ask);
    }

    public function test_a_map_question_whose_marker_cannot_be_drawn_is_dropped_and_the_mix_topped_up(): void
    {
        $set = $this->generate(repaired: false);

        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $prompts = $set->questions()->pluck('prompt')->all();
        $this->assertNotContains(self::MAP_PROMPT, $prompts);
        $this->assertCount(2, $prompts);
        $this->assertContains('Talış dağları hansı iqtisadi rayondadır?', $prompts);
    }

    public function test_the_writer_is_told_every_mark_is_drawn(): void
    {
        $this->generate(repaired: true);
        $system = collect($this->sent)->firstWhere('kind', 'exam')['data']['messages'][0]['content'] ?? '';
        $this->assertStringContainsString('Every number or letter the question points at is drawn in its figure', $system);
        $this->assertStringContainsString('AB is the side the question calls the base', $system);
    }

    public function test_a_triangle_carries_the_base_its_question_names_on_ab(): void
    {
        // As generated: "12 sm" on CA, the height dropped onto a side of 7 (the default) – almost along CB.
        $prompt = 'Şəkildə verilmiş üçbucağın sahəsi 48 sm^{2}-dir. Onun oturacağı 12 sm olarsa, bu oturacağa çəkilmiş hündürlüyün uzunluğunu tapın.';
        $fig = FigureSpec::triangleToText($prompt, ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 10, 'b' => 12], 'vertices' => ['A', 'B', 'C'], 'sides' => ['', '', '12 sm', 'h'], 'show' => ['height' => true]]);
        $this->assertSame(['12 sm', '', '', 'h'], $fig['sides']);
        $this->assertEquals(12, $fig['dims']['c']);
        // C stands over the base at the height the area gives (8), its foot inside.
        $cx = ($fig['dims']['b'] ** 2 + 144 - $fig['dims']['a'] ** 2) / 24;
        $this->assertEqualsWithDelta(8, sqrt($fig['dims']['b'] ** 2 - $cx ** 2), 0.01);
        $this->assertGreaterThan(0, $cx);
        $this->assertLessThan(12, $cx);
        // Already right: left as it is (and running it again changes nothing).
        $this->assertSame($fig, FigureSpec::triangleToText($prompt, $fig));

        // The height given: its label is the model's own writing of it.
        $given = FigureSpec::triangleToText('Sahənin oturacağı 15 metr, bu oturacağa çəkilmiş hündürlüyü isə 10 metrdir. Sahəni tapın.',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 10, 'b' => 15], 'sides' => ['10 m', '', '15 m', '10 m'], 'show' => ['height' => true]]);
        $this->assertSame(['15 m', '', '', '10 m'], $given['sides']);
    }

    public function test_an_obtuse_triangle_has_its_apex_beyond_the_base_and_a_right_one_above_b(): void
    {
        $obtuse = FigureSpec::triangleToText('Kor bucaqlı üçbucağın oturacağı 10 m, hündürlüyü 6 m-dir. Sahəsini tapın.',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 7, 'b' => 8, 'c' => 10], 'sides' => ['10 m', '', '', '6 m'], 'show' => ['height' => true]]);
        $cx = ($obtuse['dims']['b'] ** 2 + 100 - $obtuse['dims']['a'] ** 2) / 20;
        $this->assertGreaterThan(10, $cx);

        // A right triangle: C straight above B, so BC is the height – no label on it but the height's.
        $right = FigureSpec::triangleToText('Düzbucaqlı üçbucağın oturacağı 12 sm, sahəsi 30 sm²-dir. Hündürlüyü tapın.',
            ['kind' => 'shape', 'shape' => 'right_triangle', 'dims' => ['a' => 5, 'b' => 12], 'angles' => ['', '', '90°'], 'sides' => ['', '', '12 sm'], 'show' => ['height' => true]]);
        $this->assertSame('triangle', $right['shape']);
        $this->assertSame(['12 sm', '', '', 'h'], $right['sides']);
        $this->assertEqualsWithDelta(5, $right['dims']['a'], 0.01);
        $this->assertEqualsWithDelta(13, $right['dims']['b'], 0.01);

        // More than base and height given (another side's length): not touched.
        $pinned = ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 7, 'b' => 8, 'c' => 5], 'sides' => ['', '7 sm', '8 sm', 'h'], 'show' => ['height' => true]];
        $this->assertSame($pinned, FigureSpec::triangleToText('Oturacağı 8 sm, yan tərəfi 7 sm olan üçbucaq.', $pinned));
        // No height drawn: nothing to line up.
        $plain = ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 7, 'b' => 8, 'c' => 5], 'sides' => ['', '', '8 sm']];
        $this->assertSame($plain, FigureSpec::triangleToText('Oturacağı 8 sm olan üçbucaq.', $plain));
    }

    public function test_side_letters_go_opposite_their_corners(): void
    {
        $fig = FigureSpec::reconcileSideLabels(['kind' => 'shape', 'shape' => 'right_triangle', 'dims' => ['a' => 3, 'b' => 4], 'vertices' => ['A', 'B', 'C'], 'sides' => ['b', 'a', 'c'], 'angles' => ['', '', '90°']]);
        $this->assertSame(['c', 'a', 'b'], $fig['sides']);
        // Only the legs named: they go on the legs, not the hypotenuse.
        $legs = FigureSpec::reconcileSideLabels(['kind' => 'shape', 'shape' => 'right_triangle', 'dims' => ['a' => 3, 'b' => 4], 'vertices' => ['A', 'B', 'C'], 'sides' => ['b', 'a'], 'angles' => ['', '', '90°']]);
        $this->assertSame(['', 'a', 'b'], $legs['sides']);
        // Other names are the teacher's own.
        $named = ['kind' => 'shape', 'shape' => 'triangle', 'vertices' => ['K', 'L', 'M'], 'sides' => ['b', 'a', 'c']];
        $this->assertSame($named, FigureSpec::reconcileSideLabels($named));
    }

    public function test_an_obtuse_triangle_the_problem_names_is_drawn_obtuse(): void
    {
        $objects = [['id' => 'A', 'type' => 'point', 'x' => 2.6, 'y' => 5], ['id' => 'B', 'type' => 'point', 'x' => -3, 'y' => 0], ['id' => 'C', 'type' => 'point', 'x' => 5, 'y' => 0],
            ['id' => 'AB', 'type' => 'segment', 'refs' => ['A', 'B']], ['id' => 'BC', 'type' => 'segment', 'refs' => ['B', 'C']], ['id' => 'CA', 'type' => 'segment', 'refs' => ['C', 'A']]];
        $fig = OpenRouterService::scaleneConstruction('Şəkildə göstərilən kütbucaqlı üçbucaqda hündürlüklər hansı nöqtədə kəsişir?', ['kind' => 'construction', 'objects' => $objects]);
        [$a, $b, $c] = array_map(fn ($o) => [$o['x'], $o['y']], array_slice($fig['objects'], 0, 3));
        $dot = ($b[0] - $a[0]) * ($c[0] - $a[0]) + ($b[1] - $a[1]) * ($c[1] - $a[1]);
        $this->assertLessThan(0, $dot, 'the angle at A is over 90°');
        // Not straight above the middle of BC.
        $this->assertNotEquals(1.0, $a[0]);
        // Without the word, an acute triangle stays as drawn.
        $this->assertSame($objects, OpenRouterService::scaleneConstruction('Hündürlüklər hansı nöqtədə kəsişir?', ['kind' => 'construction', 'objects' => $objects])['objects']);
    }

    public function test_the_height_comes_from_the_corner_the_text_names_and_the_drawings_numbers_count(): void
    {
        // "BD hündürlüyü" of an isosceles triangle with AB = BC: B goes to the top, the drawing stays.
        $iso = FigureSpec::triangleToText('Şəkildə verilmiş bərabəryanlı $ABC$ üçbucağında $AB = BC$ və $BD$ hündürlüyü çəkilmişdir.',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 5, 'b' => 5, 'c' => 8], 'vertices' => ['A', 'B', 'C'], 'sides' => ['8', '5', '5', 'h'], 'show' => ['height' => true]]);
        $this->assertSame(['A', 'C', 'B'], $iso['vertices']);
        $this->assertSame(['8', '5', '5', 'h'], $iso['sides']);

        // No word for the base, but "10 sm" on AB and "6 sm" on the height: AB is made 10 long.
        $drawn = FigureSpec::triangleToText('Şəkildə verilmiş üçbucağın sahəsini tapın. ($a = 10 \\text{ sm}$, $h = 6 \\text{ sm}$)',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 10, 'h' => 6], 'vertices' => ['A', 'B', 'C'], 'sides' => ['10 sm', '', '', '6 sm'], 'show' => ['height' => true]]);
        $this->assertEquals(10, $drawn['dims']['c']);
        $this->assertSame(['10 sm', '', '', '6 sm'], $drawn['sides']);
        // The one number on another side: moved to AB, which is made that long.
        $moved = FigureSpec::triangleToText('Şəkildə tərəfi 10 sm və bu tərəfə çəkilmiş hündürlüyü 6 sm olan üçbucağın sahəsini tapın.',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['c' => 10, 'h' => 6], 'sides' => ['', '', '10 sm', '6 sm'], 'show' => ['height' => true]]);
        $this->assertSame(['10 sm', '', '', '6 sm'], $moved['sides']);
        // "oturacaq 10 sm … hündürlük 6 sm" in the nominative too.
        $nominative = FigureSpec::triangleToText('Şəkildəki ABC üçbucağında oturacaq 10 sm, bu oturacağa çəkilmiş hündürlük 6 sm olarsa, sahəsi nədir?',
            ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 10, 'h' => 6], 'sides' => ['10 sm', '', '6 sm'], 'show' => ['height' => true]]);
        $this->assertSame(['10 sm', '', '', '6 sm'], $nominative['sides']);
        // A height's name on a side goes onto the height.
        $named = FigureSpec::triangleToText('$h_c$ hündürlüyü', ['kind' => 'shape', 'shape' => 'triangle', 'dims' => ['a' => 6, 'b' => 7, 'c' => 8], 'sides' => ['', '', 'h_c'], 'show' => ['height' => true]]);
        $this->assertSame(['', '', '', 'h_c'], $named['sides']);
    }

    public function test_an_obtuse_triangle_with_a_height_drawn_has_the_obtuse_angle_where_the_height_falls_outside(): void
    {
        $objects = [['id' => 'A', 'type' => 'point', 'x' => -4, 'y' => 0], ['id' => 'C', 'type' => 'point', 'x' => 6, 'y' => 0], ['id' => 'B', 'type' => 'point', 'x' => 1.3, 'y' => 5],
            ['id' => 'AC', 'type' => 'segment', 'refs' => ['A', 'C']], ['id' => 'H', 'type' => 'foot', 'refs' => ['B', 'AC']]];
        $fig = OpenRouterService::scaleneConstruction('Küt bucaqlı ABC üçbucağında B təpəsindən AC tərəfinin uzantısına çəkilmiş hündürlük 6 sm-dir.', ['kind' => 'construction', 'objects' => $objects]);
        $p = array_column(array_map(fn ($o) => ['id' => $o['id'], 'p' => [$o['x'], $o['y']]], array_slice($fig['objects'], 0, 3)), 'p', 'id');
        $dot = fn ($at, $u, $v) => ($p[$u][0] - $p[$at][0]) * ($p[$v][0] - $p[$at][0]) + ($p[$u][1] - $p[$at][1]) * ($p[$v][1] - $p[$at][1]);
        // Obtuse at A or C, never at B: the foot from B then lies past the side.
        $this->assertGreaterThan(0, $dot('B', 'A', 'C'));
        $this->assertTrue($dot('A', 'B', 'C') < 0 || $dot('C', 'A', 'B') < 0);
    }
}
