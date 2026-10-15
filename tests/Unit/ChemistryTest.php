<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\ChemLatex;
use App\Support\ChemMath;
use App\Support\MathImages;
use App\Support\QuestionGrading;
use Tests\TestCase;

class ChemistryTest extends TestCase
{
    public function test_ce_becomes_plain_upright_latex_for_paper(): void
    {
        $this->assertSame('2\,\mathrm{H}_{2}\,+\,\mathrm{O}_{2}\;\rightarrow\;2\,\mathrm{H}_{2}\mathrm{O}', ChemLatex::toLatex('2H2 + O2 -> 2H2O'));
        $this->assertSame('\mathrm{Fe}^{3+}', ChemLatex::toLatex('Fe^3+'));
        $this->assertSame('\mathrm{Fe}^{3+}', ChemLatex::toLatex('Fe3+'));
        $this->assertSame('\mathrm{S}\mathrm{O}_{4}^{2-}', ChemLatex::toLatex('SO4^2-'));
        $this->assertSame('\mathrm{Ca}(\mathrm{O}\mathrm{H})_{2}', ChemLatex::toLatex('Ca(OH)2'));
        $this->assertSame('\mathrm{Na}\mathrm{Cl}\mathrm{(aq)}', ChemLatex::toLatex('NaCl(aq)'));
        $this->assertStringContainsString('\xrightarrow{\text{t°}}', ChemLatex::toLatex('CaCO3 ->[t°] CaO + CO2 ^'));
        $this->assertStringContainsString('\uparrow', ChemLatex::toLatex('CaCO3 ->[t°] CaO + CO2 ^'));
        $this->assertStringContainsString('\overset{\text{kat.}}{\rightleftharpoons}', ChemLatex::toLatex('N2 + 3H2 <=>[kat.] 2NH3'));
        $this->assertStringContainsString('\downarrow', ChemLatex::toLatex('BaCl2 + Na2SO4 -> BaSO4 v + 2NaCl'));
        $this->assertStringContainsString('\cdot', ChemLatex::toLatex('CuSO4 * 5H2O'));
        // Inside a bigger formula, and through the renderer's preparation.
        $this->assertSame('x = {\mathrm{H}_{2}\mathrm{O}}', ChemLatex::expand('x = \ce{H2O}'));
        $this->assertStringNotContainsString('\ce', MathImages::forRenderer('\ce{H2SO4}'));
    }

    public function test_a_typed_formula_is_compared_as_a_formula(): void
    {
        $this->assertTrue(QuestionGrading::sameAnswer('H2SO4', '\ce{H2SO4}'));
        $this->assertTrue(QuestionGrading::sameAnswer('H₂SO₄', '\ce{H2SO4}'));
        $this->assertTrue(QuestionGrading::sameAnswer('Fe3+', '\ce{Fe^3+}'));
        $this->assertTrue(QuestionGrading::sameAnswer('2H2 + O2 → 2H2O', '\ce{2H2 + O2 -> 2H2O}'));
        $this->assertTrue(QuestionGrading::sameAnswer('CuSO4·5H2O', '\ce{CuSO4 * 5H2O}'));
        // Letter case matters in chemistry: CO is not Co.
        $this->assertFalse(QuestionGrading::sameAnswer('Co', '\ce{CO}'));
        $this->assertFalse(QuestionGrading::sameAnswer('NaCI', 'NaCl'));
        // Not formulas: compared as before.
        $this->assertTrue(QuestionGrading::sameAnswer('paris', 'Paris'));
        $this->assertTrue(QuestionGrading::sameAnswer('x+2', 'x + 2'));
    }

    public function test_equations_balance_by_atoms_and_charge(): void
    {
        $this->assertTrue(ChemMath::balanced('2H2 + O2 -> 2H2O'));
        $this->assertFalse(ChemMath::balanced('H2 + O2 -> H2O'));
        $this->assertTrue(ChemMath::balanced('\ce{CaCO3 ->[t°] CaO + CO2 ^}'));
        $this->assertTrue(ChemMath::balanced('N2 + 3H2 <=> 2NH3'));
        $this->assertTrue(ChemMath::balanced('2Fe^3+ + Cu -> 2Fe^2+ + Cu^2+'));
        $this->assertFalse(ChemMath::balanced('Fe^3+ + Cu -> Fe^2+ + Cu^2+'), 'atoms alike, charge not');
        $this->assertTrue(ChemMath::balanced('CuSO4*5H2O -> CuSO4 + 5H2O'));
        $this->assertNull(ChemMath::balanced('just words'));
        $this->assertSame(['K' => 4, 'Fe' => 1, 'C' => 6, 'N' => 6], ChemMath::atoms('K4[Fe(CN)6]')['atoms']);
    }

    public function test_a_key_with_an_unbalanced_equation_is_replaced(): void
    {
        $checker = app(AnswerChecker::class);
        $bad = $checker->checkEquations(['type' => 'mcq', 'prompt' => 'Hidrogenin yanma tənliyi hansıdır?', 'answer' => '$\ce{H2 + O2 -> H2O}$', 'meta' => []]);
        $this->assertTrue($bad['meta']['stats_wrong']);
        $good = $checker->checkEquations(['type' => 'mcq', 'prompt' => 'Hidrogenin yanma tənliyi hansıdır?', 'answer' => '$\ce{2H2 + O2 -> 2H2O}$', 'meta' => []]);
        $this->assertArrayNotHasKey('stats_wrong', $good['meta']);
        // Asked for the one that does not balance: left alone.
        $asked = $checker->checkEquations(['type' => 'mcq', 'prompt' => 'Hansı tənlik bərabərləşdirilməyib?', 'answer' => '$\ce{H2 + O2 -> H2O}$', 'meta' => []]);
        $this->assertArrayNotHasKey('stats_wrong', $asked['meta']);
        // "The reaction below" with no reaction in the question: replaced.
        $missing = $checker->checkEquations(['type' => 'mcq', 'prompt' => 'Aşağıdakı kimyəvi reaksiya hansı növ reaksiyaya aiddir?', 'answer' => 'Neytrallaşma', 'meta' => []]);
        $this->assertTrue($missing['meta']['stats_wrong']);
        $there = $checker->checkEquations(['type' => 'mcq', 'prompt' => 'Aşağıdakı reaksiya hansı növdür? $\ce{NaOH + HCl -> NaCl + H2O}$', 'answer' => 'Neytrallaşma', 'meta' => []]);
        $this->assertArrayNotHasKey('stats_wrong', $there['meta']);
    }

    public function test_a_chemistry_test_gets_the_chemistry_writing_rule(): void
    {
        $this->assertTrue(OpenRouterService::isChemistryTopic(['subject' => 'Kimya', 'topic' => 'Turşular']));
        $this->assertTrue(OpenRouterService::isChemistryTopic(['subject' => 'Химия']));
        $this->assertFalse(OpenRouterService::isChemistryTopic(['subject' => 'Tarix', 'topic' => 'Səfəvilər']));
    }

    public function test_a_plus_typed_without_spaces_joins_formulas(): void
    {
        $this->assertSame('2H2 + O2 -> 2H2O + Q', ChemMath::tidy('2H2+O2 -> 2H2O + Q'));
        $this->assertSame('H+ + OH- -> H2O', ChemMath::tidy('H+ + OH- -> H2O'));
        $this->assertSame('Fe3+', ChemMath::tidy('Fe3+'));
        $this->assertTrue(ChemMath::balanced('\\ce{2H2+O2 -> 2H2O}'));
        $this->assertSame(ChemLatex::toLatex('CaCO3 + 2HCl'), ChemLatex::toLatex('CaCO3+2HCl'));
    }
}
