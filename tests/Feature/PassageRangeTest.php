<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamExport;
use App\Support\ExamLabels;
use App\Support\Passages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * A reading text says which questions it belongs to: "2–4-cü suallar bu
 * mətnə aiddir." above it in the PDF and the Word file.
 */
class PassageRangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_az_ordinals_follow_the_last_spoken_word(): void
    {
        $got = array_map(ExamLabels::azOrdinal(...), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 13, 20, 30, 40, 50, 60, 70, 80, 90, 100, 1000]);
        $this->assertSame(['1-ci', '2-ci', '3-cü', '4-cü', '5-ci', '6-cı', '7-ci', '8-ci', '9-cu', '10-cu', '13-cü', '20-ci', '30-cu', '40-cı', '50-ci', '60-cı', '70-ci', '80-ci', '90-cı', '100-cü', '1000-ci'], $got);
    }

    public function test_runs_group_the_same_text_spaces_aside_and_a_split_group_twice(): void
    {
        $qs = [['passage' => ''], ['passage' => 'A'], ['passage' => " A\n"], ['passage' => 'A'], ['passage' => null], ['passage' => 'A'], ['passage' => 'B']];
        $this->assertSame([1 => 3, 5 => 5, 6 => 6], Passages::runs($qs));
    }

    public function test_the_line_in_each_language(): void
    {
        $az = $this->labels('Azerbaijani');
        $this->assertSame('10–13-cü suallar bu mətnə aiddir.', ExamLabels::passageRange($az, 10, 13));
        $this->assertSame('9-cu sual bu mətnə aiddir.', ExamLabels::passageRange($az, 9, 9));
        $this->assertSame('Вопросы 2–5 относятся к этому тексту.', ExamLabels::passageRange($this->labels('Russian'), 2, 5));
        $this->assertSame('Questions 2–5 refer to this text.', ExamLabels::passageRange($this->labels('Klingon'), 2, 5));
    }

    public function test_the_pdf_and_word_name_the_questions_of_the_text(): void
    {
        $set = $this->set([
            ['prompt' => 'Birinci', 'passage' => null],
            ['prompt' => 'İkinci', 'passage' => 'Bakı Xəzərin sahilindədir.'],
            ['prompt' => 'Üçüncü', 'passage' => 'Bakı Xəzərin sahilindədir.'],
            ['prompt' => 'Dördüncü', 'passage' => 'Bakı Xəzərin sahilindədir. '],
        ]);

        $pdf = view('pdf.test', ['set' => $set, 'withAnswers' => false])->render();
        $this->assertStringContainsString('2–4-cü suallar bu mətnə aiddir. Mətni oxuyun', $pdf);
        $this->assertSame(1, substr_count($pdf, 'class="passage"'), 'printed once, a trailing space aside');

        $this->assertStringContainsString('2–4-cü suallar bu mətnə aiddir.', $this->wordXml($set));
    }

    private function labels(string $language): array
    {
        return ExamLabels::for(new QuestionSet(['language' => $language]));
    }

    private function set(array $questions): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => 'Oxu', 'language' => 'Azerbaijani', 'num_mcq' => count($questions), 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        foreach ($questions as $i => $q) {
            $set->questions()->create(['type' => 'mcq', 'position' => $i + 1, 'points' => 1, 'options' => ['a', 'b'], 'answer' => 'a', ...$q]);
        }

        return $set;
    }

    private function wordXml(QuestionSet $set): string
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($file, app(ExamExport::class)->docx($set, false));
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);

        return $xml;
    }
}
