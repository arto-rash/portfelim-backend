<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Variants told apart: on paper a boxed "Variant 2" at the top, and in the
 * app the test page lists its variants to switch between.
 */
class VariantLabelTest extends TestCase
{
    use RefreshDatabase;

    private function set(User $u, array $extra = []): QuestionSet
    {
        $set = QuestionSet::create(array_merge([
            'user_id' => $u->id, 'title' => 'Faizlər', 'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_COMPLETED, 'purpose' => QuestionSet::PURPOSE_EXAM,
        ], $extra));
        $set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => '2 + 2 = ?', 'options' => ['3', '4'], 'answer' => '4', 'points' => 1]);

        return $set;
    }

    public function test_the_test_page_gets_the_other_variants_in_order(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $group = (string) Str::uuid();
        $two = $this->set($teacher, ['group_id' => $group, 'variant_number' => 2]);
        $one = $this->set($teacher, ['group_id' => $group, 'variant_number' => 1]);
        $three = $this->set($teacher, ['group_id' => $group, 'variant_number' => 3, 'status' => QuestionSet::STATUS_PROCESSING]);
        $alone = $this->set($teacher);

        $variants = $this->actingAs($teacher)->getJson("/api/question-sets/{$two->id}")->assertOk()->json('siblings');
        $this->assertSame([$one->id, $two->id, $three->id], array_column($variants, 'id'));
        $this->assertSame([1, 2, 3], array_column($variants, 'variant_number'));
        $this->assertSame('processing', $variants[2]['status']);

        $this->actingAs($teacher)->getJson("/api/question-sets/{$alone->id}")->assertOk()->assertJsonPath('siblings', []);
    }

    public function test_another_teachers_test_is_never_listed(): void
    {
        $group = (string) Str::uuid();
        $mine = User::factory()->create(['role' => 'teacher']);
        $set = $this->set($mine, ['group_id' => $group, 'variant_number' => 1]);
        $this->set(User::factory()->create(['role' => 'teacher']), ['group_id' => $group, 'variant_number' => 2]);

        $this->actingAs($mine)->getJson("/api/question-sets/{$set->id}")->assertOk()->assertJsonPath('siblings', []);
    }

    public function test_the_printed_test_says_which_variant_it_is(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $group = (string) Str::uuid();
        $this->set($teacher, ['group_id' => $group, 'variant_number' => 1]);
        $two = $this->set($teacher, ['group_id' => $group, 'variant_number' => 2]);
        $alone = $this->set($teacher);

        foreach (['pdf.test' => ['set' => $two, 'withAnswers' => false], 'pdf.answers' => ['set' => $two]] as $view => $data) {
            $html = view($view, $data)->render();
            $this->assertMatchesRegularExpression('/<div class="variant">Variant 2<\/div>/', $html, $view);
            $this->assertStringContainsString('<div class="title">Faizlər', $html);
            $this->assertLessThan(strpos($html, 'class="variant"'), strpos($html, 'class="title"'), 'the variant comes under the title');
        }
        $this->assertStringNotContainsString('class="variant"', view('pdf.test', ['set' => $alone, 'withAnswers' => false])->render());

        $docx = app(ExamExport::class)->docx($two, false);
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $docx);
        $zip = new ZipArchive;
        $zip->open($tmp);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmp);
        $this->assertStringContainsString('Variant 2', $xml);
        $this->assertGreaterThan(strpos($xml, 'Faizlər'), strpos($xml, 'Variant 2'), 'the variant comes under the title');
    }
}
