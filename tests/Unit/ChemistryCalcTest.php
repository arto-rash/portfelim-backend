<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Support\ChemMath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChemistryCalcTest extends TestCase
{
    public function test_molar_masses_from_school_masses(): void
    {
        $this->assertSame(98.0, ChemMath::molarMass('H2SO4'));
        $this->assertSame(74.0, ChemMath::molarMass('Ca(OH)2'));
        $this->assertSame(250.0, ChemMath::molarMass('CuSO4·5H2O'));
        $this->assertSame(36.5, ChemMath::molarMass('HCl'));
        $this->assertNull(ChemMath::molarMass('Xy2'));
    }

    /** @return array<string, array{string, float|null}> */
    public static function questions(): array
    {
        return [
            'molar mass' => ['$\ce{H2SO4}$-ün molyar kütləsi nə qədərdir?', 98],
            'hydrate' => ['$\ce{CuSO4 * 5H2O}$ kristalhidratının molyar kütləsi neçədir?', 250],
            'mass from moles' => ['2 mol $\ce{H2SO4}$-ün kütləsi neçə qramdır?', 196],
            'moles from mass' => ['36,5 q $\ce{HCl}$ neçə mol təşkil edir?', 1],
            'volume' => ['Normal şəraitdə 0,5 mol $\ce{CO2}$ hansı həcmi tutur?', 11.2],
            'mass from volume' => ['Normal şəraitdə 44,8 l $\ce{O2}$-nin kütləsi neçə qramdır?', 64],
            'molecules' => ['3 mol $\ce{H2O}$-da neçə molekul var?', 1.806e24],
            'mass fraction' => ['$\ce{H2SO4}$-də kükürdün kütlə payını (%) hesablayın.', 32.65],
            'ru moles' => ['Какое количество вещества составляет 8 г $\ce{NaOH}$?', 0.2],
            'mass number ru' => ['Атом содержит 17 протонов и 18 нейтронов. Чему равно массовое число?', 35],
            'mass number az' => ['Bir elementin atomunda 12 proton və 14 neytron varsa, onun kütlə ədədi nəyə bərabərdir?', 26],
            'neutrons' => ['Kütlə ədədi 35 olan xlor atomunda neçə neytron var?', 18],
            'ion electrons' => ['$\ce{Fe^2+}$ ionunda neçə elektron var?', 24],
            'equation' => ['Сколько граммов воды образуется при сгорании 4 г водорода $\ce{H2}$? $\ce{2H2 + O2 -> 2H2O}$ Масса $\ce{H2O}$?', 36],
            'litres from an equation' => ['Ammonyakın ($\ce{NH3}$) sintezi reaksiyasında ($\ce{N2 + 3H2 -> 2NH3}$) normal şəraitdə 11,2 litr hidrogen ($\ce{H2}$) sərf olunarsa, neçə litr ammonyak ($\ce{NH3}$) alınar?', 7.47],
            'formula as maths' => ['16 q hidrogen peroksid ($\text{H}_{2}\text{O}_{2}$) neçə moldur?', 0.4706],
            'mol miqdarı, capital L' => ['Normal şəraitdə 5,6 L karbon qazının ($\ce{CO2}$) mol miqdarı nə qədərdir?', 0.25],
            'solution fraction, water' => ['20 q duz 80 q suda həll edildi. Alınan məhlulda duzun kütlə payı neçə faizdir?', 20],
            'solution fraction, solution' => ['200 q məhlulda 30 q $\ce{NaCl}$ var. Duzun kütlə payını tapın.', 15],
            'molar concentration' => ['0,5 mol $\ce{NaCl}$ 2 l məhlulda həll edilib. Məhlulun molyar qatılığı nədir?', 0.25],
            'molar concentration ml' => ['4 q $\ce{NaOH}$ 200 ml məhlulda həll edilib. Molyar qatılığı hesablayın.', 0.5],
            'no equation, shared element' => ['2 mol kalsium karbonat ($\ce{CaCO3}$) parçalandıqda neçə qram kalsium oksid ($\ce{CaO}$) alınır?', 112],
            'no equation, 1 : 2' => ['16 q $\ce{Fe2O3}$-dən neçə qram dəmir ($\ce{Fe}$) alınar?', 11.2],
            'no equation, only H and O shared' => ['4 q $\ce{H2}$ yandıqda neçə qram $\ce{H2O}$ alınar?', null],
            'not chemistry' => ['Hansı ölkə ən çox neft istehsal edir?', null],
            'two substances' => ['$\ce{NaCl}$ və $\ce{KCl}$-un molyar kütlələrini müqayisə edin.', null],
            'unbalanced equation' => ['4 q $\ce{H2}$ yandıqda neçə qram $\ce{H2O}$ alınar? $\ce{H2 + O2 -> H2O}$', null],
        ];
    }

    #[DataProvider('questions')]
    public function test_a_calculation_is_worked_out_from_the_question(string $prompt, ?float $want): void
    {
        $got = ChemMath::solve($prompt);
        if ($want === null) {
            $this->assertNull($got);

            return;
        }
        $this->assertNotNull($got, $prompt);
        $this->assertTrue(ChemMath::matches($want, $got['value'], $got['name']), "{$prompt}: {$got['value']}");
    }

    public function test_a_wrong_key_is_moved_a_blank_fixed_and_a_right_one_verified(): void
    {
        $checker = app(AnswerChecker::class);
        $mcq = ['type' => 'mcq', 'prompt' => '2 mol $\ce{H2SO4}$-ün kütləsi neçə qramdır?', 'options' => ['98 q', '186 q', '196 q', '49 q'], 'answer' => '186 q'];
        $fixed = $checker->checkChemistry($mcq, $note);
        $this->assertSame('196 q', $fixed['answer']);
        $this->assertSame('calc', $fixed['meta']['verified']);
        $this->assertNotNull($note);

        $blank = $checker->checkChemistry(['type' => 'fill_blank', 'prompt' => 'Normal şəraitdə 0,5 mol $\ce{CO2}$ hansı həcmi tutur (l)?', 'answer' => '22,4'], $note);
        $this->assertSame('11.2', $blank['answer']);
        $this->assertContains('11,2', $blank['meta']['accept']);

        $right = $checker->checkChemistry(['type' => 'mcq', 'prompt' => '$\ce{Ca(OH)2}$-nin molyar kütləsi neçədir?', 'options' => ['74 q/mol', '57 q/mol'], 'answer' => '74 q/mol'], $note);
        $this->assertSame('calc', $right['meta']['verified']);
        $this->assertNull($note);

        $noOption = $checker->checkChemistry(['type' => 'mcq', 'prompt' => '$\ce{HCl}$-in molyar kütləsi neçədir?', 'options' => ['35', '37', '38', '40'], 'answer' => '37'], $note);
        $this->assertTrue($noOption['meta']['stats_wrong']);

        // Millilitres for litres: a unit, not a slip; left alone.
        $ml = ['type' => 'fill_blank', 'prompt' => 'Normal şəraitdə 0,5 mol $\ce{CO2}$ neçə ml həcm tutur?', 'answer' => '11200'];
        $this->assertSame($ml, $checker->checkChemistry($ml, $note));
    }

    public function test_an_open_answer_is_only_flagged_for_the_teacher(): void
    {
        $checker = app(AnswerChecker::class);
        $prompt = '2 mol $\ce{H2SO4}$-ün kütləsini hesablayın.';
        $wrong = $checker->checkChemistry(['type' => 'open', 'prompt' => $prompt, 'answer' => 'm = n · M = 2 · 98 = 186 q'], $note);
        $this->assertTrue($wrong['meta']['check_key']);
        $this->assertStringContainsString('196', $wrong['meta']['key_suggestion']);
        $this->assertSame('m = n · M = 2 · 98 = 186 q', $wrong['answer']);
        $right = $checker->checkChemistry(['type' => 'open', 'prompt' => $prompt, 'answer' => 'M = 98 q/mol, m = 2 · 98 = 196 q'], $note);
        $this->assertArrayNotHasKey('meta', $right);
    }
}
