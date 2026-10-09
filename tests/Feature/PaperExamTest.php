<?php

namespace Tests\Feature;

use App\Models\AnswerSheet;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Support\SheetLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Paper exams: the sheet's layout (shared with the phone reader as a
 * fixture), printing, and a read sheet becoming a graded submission.
 */
class PaperExamTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/fixtures/sheet-layout.json';

    private User $teacher;

    private QuestionSet $set;

    private string $group = 'paper-group-0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        foreach ([1, 2] as $v) {
            $set = QuestionSet::create([
                'user_id' => $this->teacher->id, 'group_id' => $this->group, 'variant_number' => $v, 'title' => 'Kəsrlər',
                'language' => 'Azerbaijani', 'num_mcq' => 6, 'num_open' => 1, 'status' => 'completed', 'credits_spent' => 0,
            ]);
            $this->questions($set);
            $this->set ??= $set;
        }
    }

    private function questions(QuestionSet $set): void
    {
        $q = fn (array $a) => $set->questions()->create($a + ['points' => 1, 'position' => $set->questions()->count() + 1]);
        $q(['type' => 'mcq', 'prompt' => '1/2 + 1/4?', 'options' => ['3/4', '2/6', '1/8', '2/4'], 'answer' => '3/4']);
        $q(['type' => 'true_false', 'prompt' => '1/2 = 2/4', 'options' => ['Doğru', 'Yanlış'], 'answer' => 'Doğru']);
        $q(['type' => 'matching', 'prompt' => 'Uyğunlaşdırın', 'options' => [['l' => '1/2', 'r' => '0,5'], ['l' => '1/4', 'r' => '0,25'], ['l' => '3/4', 'r' => '0,75']], 'answer' => '']);
        $q(['type' => 'ordering', 'prompt' => 'Artan sıra', 'options' => ['1/4', '1/2', '3/4', '1'], 'answer' => '']);
        $q(['type' => 'fill_blank', 'prompt' => '5/2 = ____', 'options' => [], 'answer' => '2.5']);
        $q(['type' => 'fill_blank', 'prompt' => 'Surəti nədir?', 'options' => [], 'answer' => 'üst']);
        $q(['type' => 'open', 'prompt' => 'İzah edin.', 'options' => [], 'answer' => 'Ortaq məxrəc.', 'points' => 3]);
        for ($i = 0; $i < 30; $i++) {
            $q(['type' => 'mcq', 'prompt' => "Sual $i", 'options' => ['a', 'b', 'c', 'd', 'e'], 'answer' => 'c']);
        }
    }

    public function test_the_layout_keeps_everything_on_the_page_apart_and_matches_the_readers_copy(): void
    {
        $layout = SheetLayout::layout($this->set->load('questions'));
        $this->assertSame(1, $layout['version']);
        $types = collect($layout['blocks'])->countBy('type')->all();
        $this->assertEquals(['choice' => 32, 'grid' => 2, 'digits' => 1, 'write' => 2], $types);

        // Every bubble on the page, inside the markers, and no two blocks overlap on a page.
        $boxes = [];
        foreach ($layout['blocks'] as $b) {
            $this->assertGreaterThanOrEqual(16, $b['y']);
            $this->assertLessThanOrEqual(279, $b['y'] + $b['h'], "block {$b['n']} runs off the page");
            foreach ($b['fields'] as $f) {
                foreach ($f['bubbles'] as $bub) {
                    $this->assertTrue($bub['x'] > 16 && $bub['x'] < 194 && $bub['y'] > 16 && $bub['y'] < 281);
                }
            }
            foreach ($boxes as $o) {
                $apart = $o['page'] !== $b['page'] || $b['x'] >= $o['x'] + $o['w'] || $o['x'] >= $b['x'] + $b['w'] || $b['y'] >= $o['y'] + $o['h'] || $o['y'] >= $b['y'] + $b['h'];
                $this->assertTrue($apart, "blocks {$o['n']} and {$b['n']} overlap");
            }
            $boxes[] = $b;
        }

        // The phone reader works from the same description (frontend lib/omr/fixtures).
        $json = json_encode($layout, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
        if (getenv('UPDATE_FIXTURES')) {
            file_put_contents(base_path(self::FIXTURE), $json);
        }
        $this->assertJsonStringEqualsJsonString((string) file_get_contents(base_path(self::FIXTURE)), $json);
    }

    public function test_a_paper_exam_alternates_variants_and_prints(): void
    {
        $quiz = $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/groups/{$this->group}/paper", ['names' => ['Aynur', 'Babək', 'Cavid', '  ']])
            ->assertCreated()->json();
        $this->assertCount(3, $quiz['sheets']);
        $this->assertSame(['Aynur', 'Babək', 'Cavid'], array_column($quiz['sheets'], 'student_name'));
        $this->assertNotSame($quiz['sheets'][0]['question_set_id'], $quiz['sheets'][1]['question_set_id'], 'neighbours get different variants');

        $shown = $this->getJson("/api/paper/{$quiz['id']}")->assertOk()->json();
        $this->assertCount(2, $shown['layouts']);

        $pdf = $this->withHeader('Accept-Language', 'az')->get("/api/paper/{$quiz['id']}/sheets")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('kesrler-cavab-vereqleri.pdf', $pdf->headers->get('Content-Disposition'));

        // Closed to online students.
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/quiz/{$quiz['id']}/start", ['name' => 'X'])->assertForbidden();
    }

    public function test_a_read_sheet_is_graded_like_an_online_attempt(): void
    {
        Storage::fake('local');
        $quizId = $this->actingAs($this->teacher, 'sanctum')->postJson("/api/groups/{$this->group}/paper", ['count' => 2])->json('id');
        $sheet = AnswerSheet::where('quiz_id', $quizId)->where('question_set_id', $this->set->id)->firstOrFail();
        $qs = $this->set->questions()->orderBy('position')->get()->values();
        [$mcq, $tf, $match, $order, $num] = [$qs[0], $qs[1], $qs[2], $qs[3], $qs[4]];

        // The right display letters for matching and ordering, as printed (their deterministic shuffle).
        $mShow = array_flip($match->shuffledIndexes(3));
        $oShow = array_flip($order->shuffledIndexes(4));
        $read = [
            (string) $mcq->id => ['answer' => 0],
            (string) $tf->id => ['answer' => 1], // wrong
            (string) $match->id => ['0' => $mShow[0], '1' => $mShow[1], '2' => $mShow[2]],
            (string) $order->id => ['0' => $oShow[0], '1' => $oShow[1], '2' => $oShow[2], '3' => $oShow[3]],
            (string) $num->id => ['0' => '2', '1' => ',', '2' => '5', '3' => null, '4' => null],
        ];
        $page1 = $this->postJson("/api/paper/{$quizId}/scans", [
            'code' => strtolower($sheet->code), 'page' => 1, 'read' => $read, 'name' => 'Leyla Əliyeva',
            'image' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0fake"),
        ])->assertOk()->json();

        $this->assertSame('Leyla Əliyeva', $page1['student_name']);
        $this->assertTrue($page1['correct'][$mcq->id]);
        $this->assertFalse($page1['correct'][$tf->id]);
        $this->assertTrue($page1['correct'][$match->id]);
        $this->assertTrue($page1['correct'][$order->id]);
        $this->assertTrue($page1['correct'][$num->id], '2,5 marked = 2.5 in the key');

        $sub = QuizSubmission::findOrFail($page1['submission_id']);
        $this->assertSame($sheet->id, $sub->answer_sheet_id);
        Storage::disk('local')->assertExists("scans/{$quizId}/{$sheet->code}-1.jpg");
        $this->get("/api/paper/{$quizId}/scans/{$sub->id}/1")->assertOk();

        // Reading the page again replaces it; still one submission per sheet.
        $read[(string) $tf->id] = ['answer' => 0];
        $again = $this->postJson("/api/paper/{$quizId}/scans", ['code' => $sheet->code, 'page' => 1, 'read' => $read])->assertOk()->json();
        $this->assertTrue($again['correct'][$tf->id]);
        $this->assertSame(1, QuizSubmission::where('answer_sheet_id', $sheet->id)->count());

        // Paper submissions are in the quiz's results like any other.
        $results = $this->getJson("/api/quizzes/{$quizId}")->assertOk()->json();
        $this->assertSame('Leyla Əliyeva', $results['submissions'][0]['student_name']);

        $this->postJson("/api/paper/{$quizId}/scans", ['code' => 'NOPE1234', 'page' => 1, 'read' => []])->assertNotFound();
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->getJson("/api/paper/{$quizId}")->assertNotFound();
    }

    public function test_sheet_photos_are_deleted_after_the_keeping_period(): void
    {
        Storage::fake('local');
        $quizId = $this->actingAs($this->teacher, 'sanctum')->postJson("/api/groups/{$this->group}/paper", ['count' => 1])->json('id');
        $sheet = AnswerSheet::where('quiz_id', $quizId)->firstOrFail();
        $this->postJson("/api/paper/{$quizId}/scans", ['code' => $sheet->code, 'page' => 1, 'read' => [], 'image' => base64_encode("\xFF\xD8\xFF\xE0x")])->assertOk();
        $path = "scans/{$quizId}/{$sheet->code}-1.jpg";
        Storage::disk('local')->assertExists($path);

        $this->artisan('paper:prune-scans')->assertSuccessful();
        Storage::disk('local')->assertExists($path); // still within the period

        $this->travel(91)->days();
        $this->artisan('paper:prune-scans')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame([], QuizSubmission::firstOrFail()->scan_read['images']);
    }
}
