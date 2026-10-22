<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\Astro;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use Tests\TestCase;

class AstronomyFiguresTest extends TestCase
{
    public function test_the_numbers_as_the_frontend_works_them_out(): void
    {
        // lib/figures/astronomy.test.ts has the same cases.
        $this->assertEqualsWithDelta(14.8446, Astro::dayLength(40, 23.44), 1e-4);
        $this->assertEqualsWithDelta(24, Astro::dayLength(70, 23.44), 1e-9);
        $this->assertEqualsWithDelta(12, Astro::dayLength(55, 0), 1e-9);
        $this->assertEqualsWithDelta(-3, Astro::facts(['kind' => 'earth', 'setup' => 'zones', 'lonA' => 50, 'lonB' => 0, 'time' => 15, 'rule' => 'zone', 'unknown' => 'dt'])['value'], 1e-9);
        $this->assertNull(Astro::facts(['kind' => 'earth', 'setup' => 'zones', 'lonA' => 50, 'lonB' => 0, 'time' => 15, 'unknown' => 'time'])['value'], 'a clock time is not one number');
        $this->assertEqualsWithDelta(60, Astro::facts(['kind' => 'sky', 'setup' => 'trails', 'hours' => 4, 'unknown' => 'angle'])['value'], 1e-9);
        $this->assertEqualsWithDelta(70, Astro::facts(['kind' => 'sky', 'setup' => 'sphere', 'lat' => 40, 'dec' => 20, 'unknown' => 'h'])['value'], 1e-9);
        $this->assertEqualsWithDelta(70, Astro::facts(['kind' => 'sky', 'setup' => 'sphere', 'lat' => 40, 'dec' => 60, 'unknown' => 'h'])['value'], 1e-9);
        $this->assertEqualsWithDelta(2, Astro::facts(['kind' => 'kepler', 'setup' => 'orbit', 'rp' => 1, 'ra' => 3, 'unknown' => 'a'])['value'], 1e-9);
        $this->assertEqualsWithDelta(0.5, Astro::facts(['kind' => 'kepler', 'setup' => 'orbit', 'rp' => 1, 'ra' => 3, 'unknown' => 'e'])['value'], 1e-9);
        $this->assertEqualsWithDelta(8, Astro::facts(['kind' => 'kepler', 'setup' => 'third', 'a1' => 1, 't1' => 1, 'a2' => 4, 'unknown' => 'T2'])['value'], 1e-9);
        $this->assertEqualsWithDelta(4, Astro::facts(['kind' => 'kepler', 'setup' => 'third', 'a1' => 1, 't1' => 1, 't2' => 8, 'unknown' => 'a2'])['value'], 1e-9);
        $this->assertEqualsWithDelta(4, Astro::facts(['kind' => 'kepler', 'setup' => 'areas', 'e' => 0.6, 'unknown' => 'ratio'])['value'], 1e-9);
        $this->assertStringContainsString('Mars', Astro::facts(['kind' => 'solar', 'view' => 'orbits', 'mark' => 4])['words']);
        $this->assertStringContainsString('first quarter', Astro::facts(['kind' => 'moon', 'setup' => 'phases', 'mark' => 3])['words']);
    }

    public function test_cleaning_keeps_what_each_set_up_draws(): void
    {
        $this->assertSame(['v' => 1, 'kind' => 'solar', 'view' => 'orbits', 'mark' => 3], FigureSpec::clean(['kind' => 'solar', 'view' => 'x', 'mark' => 3, 'labels' => 'names']));
        $this->assertArrayNotHasKey('mark', FigureSpec::clean(['kind' => 'solar', 'view' => 'sizes', 'mark' => 9]));
        // The equator and Greenwich are real places: 0 is kept.
        $d = FigureSpec::clean(['kind' => 'earth', 'setup' => 'daynight', 'date' => 'equinox', 'lat' => 0, 'lonA' => 5, 'unknown' => 'day']);
        $this->assertSame(['v' => 1, 'kind' => 'earth', 'setup' => 'daynight', 'date' => 'equinox', 'lat' => 0, 'unknown' => 'day'], $d);
        $z = FigureSpec::clean(['kind' => 'earth', 'setup' => 'zones', 'lonA' => 0, 'lonB' => 200, 'nameA' => 'London', 'time' => 30, 'unknown' => 'dt']);
        $this->assertSame(0, $z['lonA']);
        $this->assertArrayNotHasKey('lonB', $z);
        $this->assertArrayNotHasKey('time', $z);
        $this->assertSame(['setup' => 'sphere', 'lat' => 41, 'dec' => -10, 'unknown' => 'h'], array_diff_key(FigureSpec::clean(['kind' => 'sky', 'setup' => 'sphere', 'lat' => 41, 'dec' => -10, 'hours' => 3, 'unknown' => 'h']), ['v' => 1, 'kind' => 1]));
        $this->assertArrayNotHasKey('unknown', FigureSpec::clean(['kind' => 'kepler', 'setup' => 'orbit', 'rp' => 1, 'ra' => 3, 'unknown' => 'T2']));
        $this->assertSame('az', FigureSpec::withUnitsIn(FigureSpec::clean(['kind' => 'moon', 'setup' => 'phases']), 'Azerbaijani')['lang']);
    }

    public function test_the_models_shape_and_back(): void
    {
        $figures = [
            ['kind' => 'solar', 'view' => 'sizes', 'labels' => 'numbers', 'mark' => 6],
            ['kind' => 'moon', 'setup' => 'phases', 'mark' => 5, 'seen' => false],
            ['kind' => 'moon', 'setup' => 'eclipse', 'eclipse' => 'lunar', 'ask' => true],
            ['kind' => 'earth', 'setup' => 'seasons', 'mark' => 2],
            ['kind' => 'earth', 'setup' => 'daynight', 'date' => 'december', 'lat' => -30, 'unknown' => 'night', 'show' => ['values' => true]],
            ['kind' => 'earth', 'setup' => 'zones', 'lonA' => 0, 'lonB' => 135, 'nameA' => 'London', 'nameB' => 'Tokio', 'time' => 9.5, 'rule' => 'zone', 'unknown' => 'time'],
            ['kind' => 'sky', 'setup' => 'dipper', 'turn' => 90, 'ask' => true],
            ['kind' => 'sky', 'setup' => 'trails', 'hours' => 2.5, 'unknown' => 'angle'],
            ['kind' => 'sky', 'setup' => 'sphere', 'lat' => 0, 'dec' => 0, 'unknown' => 'h'],
            ['kind' => 'kepler', 'setup' => 'orbit', 'rp' => 147, 'ra' => 152, 'unit' => 'mkm', 'unknown' => 'e'],
            ['kind' => 'kepler', 'setup' => 'areas', 'e' => 0.5, 'unknown' => 'ratio'],
            ['kind' => 'kepler', 'setup' => 'third', 'a1' => 1, 't1' => 1, 'a2' => 1.524, 'names' => ['Yer', 'Mars'], 'unknown' => 'T2'],
        ];
        foreach ($figures as $raw) {
            $f = FigureSpec::clean($raw);
            $this->assertNotNull($f, json_encode($raw));
            $this->assertEquals($f, OpenRouterService::figureFrom(OpenRouterService::figureForModel($f)), json_encode($raw));
        }
        // A block the model left at "none" is no figure.
        $this->assertNull(OpenRouterService::figureFrom(['kind' => 'kepler', 'kepler' => ['setup' => 'none']]));
    }

    public function test_topics_and_keys(): void
    {
        // Switched off until it is ready (2026-10-22): no subject, geography or physics topic is offered its drawings yet.
        // When it is switched on: 'Ayın fazaları' → kinds moon first, 'Законы Кеплера' → kepler first, geography's
        // seasons and time zones → earth, physics' Kepler → kepler (see FigureIntent::astronomyKinds).
        $this->assertNotSame('astronomy', FigureIntent::for('Astronomiya', 'Ayın fazaları və tutulmalar', null, 11)['kind']);
        $this->assertSame('map', FigureIntent::for('Coğrafiya', 'Yerin öz oxu ətrafında fırlanması, gecə-gündüz, saat qurşaqları', null, 6)['kind']);
        $this->assertNotContains('kepler', FigureIntent::for('Fizika', 'Kepler qanunları, planetlərin hərəkəti', null, 10)['kinds'] ?? []);
        // The topics' drawings themselves, ready for then.
        $this->assertSame('moon', FigureIntent::astronomyKinds('ayin fazalari ve tutulmalar')[0]);
        $this->assertSame('sky', FigureIntent::astronomyKinds('burcler, qutb ulduzu, sema sferasi')[0]);

        $f = FigureSpec::clean(['kind' => 'kepler', 'setup' => 'third', 'a1' => 1, 't1' => 1, 'a2' => 4, 'unknown' => 'T2']);
        $q = ['type' => 'mcq', 'prompt' => 'Planetin Günəşdən orta məsafəsi 4 a.v.-dir. Onun fırlanma dövrü neçə ildir?', 'options' => ['4 il', '8 il', '16 il', '64 il'], 'answer' => '16 il', 'figure' => $f];
        $this->assertSame('8 il', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
        $s = FigureSpec::clean(['kind' => 'sky', 'setup' => 'sphere', 'lat' => 40, 'dec' => 20, 'unknown' => 'h']);
        $q = ['type' => 'mcq', 'prompt' => 'φ = 40° en dairəsində δ = 20° meylli ulduzun yuxarı kulminasiya hündürlüyü nə qədərdir?', 'options' => ['50°', '60°', '70°', '110°'], 'answer' => '70°', 'figure' => $s];
        $this->assertSame('calc', app(AnswerChecker::class)->checkLight($q, $note)['meta']['verified']);
        // A clock's time is never "corrected".
        $z = FigureSpec::clean(['kind' => 'earth', 'setup' => 'zones', 'lonA' => 50, 'lonB' => 0, 'time' => 15, 'unknown' => 'time']);
        $q = ['type' => 'mcq', 'prompt' => 'Bakıda (50° ş.u.) saat 15:00-dır. Londonda (0°) yerli vaxtla saat neçədir?', 'options' => ['11:40', '12:00', '18:20'], 'answer' => '11:40', 'figure' => $z];
        $this->assertSame('11:40', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_an_astronomy_schema_fits_the_providers_budget(): void
    {
        $kinds = (new \ReflectionClass(OpenRouterService::class))->getMethod('figureKinds');
        $schema = (new \ReflectionClass(OpenRouterService::class))->getMethod('figureSchema');
        $offered = $kinds->invoke(null, ['figure_intent' => ['kind' => 'astronomy', 'share' => 0.35, 'kinds' => Astro::KINDS]]);
        foreach (Astro::KINDS as $k) {
            $this->assertContains($k, $offered);
        }
        $this->assertLessThan(7000, strlen((string) json_encode($schema->invoke(null, $offered))));
    }
}
