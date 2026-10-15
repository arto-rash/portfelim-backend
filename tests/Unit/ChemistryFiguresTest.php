<?php

namespace Tests\Unit;

use App\Support\FigureSpec;
use Tests\TestCase;

class ChemistryFiguresTest extends TestCase
{
    public function test_an_atom_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'atom', 'z' => 17, 'charge' => -1, 'massNumber' => 37, 'view' => 'lewis', 'show' => ['nucleus' => false, 'hideCounts' => 1, 'symbol' => true, 'colors' => true], 'extra' => 'x', 'lang' => 'ru']);
        $this->assertSame(['v' => 1, 'kind' => 'atom', 'z' => 17, 'charge' => -1, 'massNumber' => 37, 'view' => 'lewis', 'show' => ['nucleus' => false, 'hideCounts' => true], 'lang' => 'ru'], $f);
    }

    public function test_an_atom_out_of_range_is_trimmed_or_dropped(): void
    {
        // Charge clamped to ±3 and to Z (H can lose one electron only); a mass number below Z is dropped; an unknown view means shells.
        $this->assertSame(['v' => 1, 'kind' => 'atom', 'z' => 1, 'charge' => 1], FigureSpec::clean(['kind' => 'atom', 'z' => 1, 'charge' => 5, 'massNumber' => 0, 'view' => 'cloud']));
        $this->assertSame(['v' => 1, 'kind' => 'atom', 'z' => 8, 'charge' => -3], FigureSpec::clean(['kind' => 'atom', 'z' => 8, 'charge' => -7, 'massNumber' => 4]));
        $this->assertNull(FigureSpec::clean(['kind' => 'atom', 'z' => 119]));
        $this->assertNull(FigureSpec::clean(['kind' => 'atom']));
    }
    // Paste into tests/Unit/DiagramFigureTest.php (or a new MoleculeFigureTest with `use App\Support\FigureSpec;`).

    public function test_a_molecule_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'molecule', 'id' => 'c2h5oh', 'view' => 'ballstick', 'lang' => 'ru', 'show' => ['name' => 1, 'formula' => false, 'mass' => true],
            'marks' => [['atom' => 2, 'n' => 1], ['atom' => 2, 'hidden' => true], ['bond' => 0, 'n' => 1, 'hidden' => true], ['atom' => 99, 'n' => 3], ['bond' => 8, 'n' => 4], ['atom' => 4], 'junk', ['atom' => 3, 'bond' => 1, 'n' => 5]]]);
        $this->assertSame(['v' => 1, 'kind' => 'molecule', 'id' => 'c2h5oh', 'view' => 'ballstick',
            'marks' => [['atom' => 2, 'n' => 1], ['bond' => 0, 'hidden' => true], ['atom' => 3, 'n' => 5]],
            'show' => ['name' => true], 'lang' => 'ru'], $f);
    }

    public function test_a_molecule_outside_the_library_is_dropped_and_lewis_only_where_it_exists(): void
    {
        $this->assertNull(FigureSpec::clean(['kind' => 'molecule', 'id' => '../etc/passwd']));
        $this->assertNull(FigureSpec::clean(['kind' => 'molecule']));
        $this->assertSame(['v' => 1, 'kind' => 'molecule', 'id' => 'glucose'], FigureSpec::clean(['kind' => 'molecule', 'id' => 'glucose', 'view' => 'lewis']));
        $this->assertSame('lewis', FigureSpec::clean(['kind' => 'molecule', 'id' => 'h2o', 'view' => 'lewis'])['view']);
        $this->assertArrayNotHasKey('view', FigureSpec::clean(['kind' => 'molecule', 'id' => 'h2o', 'view' => 'structural']));
        $this->assertCount(31, FigureSpec::MOLECULES);
        // A bond index past the molecule's last bond is dropped (benzene has 12).
        $this->assertSame([['bond' => 11, 'n' => 1]], FigureSpec::clean(['kind' => 'molecule', 'id' => 'benzene', 'marks' => [['bond' => 11, 'n' => 1], ['bond' => 12, 'n' => 2]]])['marks']);
    }


// Test methods for a PHPUnit class using App\Support\FigureSpec (e.g. tests/Unit/DiagramFigureTest.php).

    public function test_a_solubility_table_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'solubility', 'view' => 'part', 'cations' => ['Cu2+', 'Na+', 'Xx+', 'Na+'], 'anions' => ['NO3-', 'OH-', '<b>'],
            'marks' => [['cation' => 'Ag+', 'anion' => 'Cl-', 'hidden' => 1], ['cation' => 'Ag+', 'anion' => 'Cl-', 'color' => 'red'], ['cation' => 'Ba2+', 'anion' => 'SO42-', 'n' => 1, 'color' => 'pink'],
                ['cation' => 'Ba2+', 'anion' => 'Cl-', 'n' => 1], ['cation' => 'Zz', 'anion' => 'Cl-', 'n' => 2]],
            'show' => ['colors' => false], 'lang' => 'ru', 'extra' => 'x']);
        $this->assertSame(['v' => 1, 'kind' => 'solubility', 'view' => 'part', 'cations' => ['Na+', 'Cu2+'], 'anions' => ['OH-', 'NO3-'],
            'marks' => [['cation' => 'Ag+', 'anion' => 'Cl-', 'hidden' => true], ['cation' => 'Ba2+', 'anion' => 'SO42-', 'n' => 1]],
            'show' => ['colors' => false], 'lang' => 'ru'], $f);
        // The whole table keeps no row or column picks; colours on is the default.
        $this->assertSame(['v' => 1, 'kind' => 'solubility'], FigureSpec::clean(['kind' => 'solubility', 'view' => 'full', 'cations' => ['Na+'], 'show' => ['colors' => true]]));
    }

    public function test_an_activity_series_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'activity', 'view' => 'wrap', 'symbols' => ['Cu', 'Zn', 'Fe', 'Xx'], 'show' => ['bands' => 1],
            'marks' => [['symbol' => 'Fe', 'hidden' => true], ['symbol' => 'Au', 'n' => 1], ['symbol' => 'Zn', 'n' => 3, 'color' => 'yellow'], ['symbol' => 'Zn', 'color' => 'red']]]);
        $this->assertSame(['Zn', 'Fe', 'Cu'], $f['symbols']);
        $this->assertSame([['symbol' => 'Fe', 'hidden' => true], ['symbol' => 'Zn', 'n' => 3, 'color' => 'yellow']], $f['marks']);
        $this->assertSame(['bands' => true], $f['show']);
        $this->assertSame('wrap', $f['view']);
        // One metal is not a series; the whole series needs no list.
        $this->assertArrayNotHasKey('symbols', FigureSpec::clean(['kind' => 'activity', 'symbols' => ['Fe']]));
    }

    public function test_a_ph_scale_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'ph', 'markers' => [['ph' => 2, 'label' => ' limon  şirəsi '], ['ph' => '7.04'], ['ph' => 15], ['ph' => 'x'], ['ph' => 12.5, 'n' => 1], ['ph' => 10, 'n' => 1]],
            'show' => ['indicators' => true, 'words' => false], 'lang' => 'de']);
        $this->assertSame([['ph' => 2, 'label' => 'limon şirəsi'], ['ph' => 7], ['ph' => 12.5, 'n' => 1], ['ph' => 10]], $f['markers']);
        $this->assertSame(['indicators' => true, 'words' => false], $f['show']);
        $this->assertArrayNotHasKey('lang', $f);
        $this->assertCount(12, FigureSpec::clean(['kind' => 'ph', 'markers' => array_fill(0, 30, ['ph' => 7])])['markers']);
    }
}
