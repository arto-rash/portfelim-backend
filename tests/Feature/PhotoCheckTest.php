<?php

namespace Tests\Feature;

use App\Models\PhotoPaper;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Photo check: a student's written test, read from photos by the AI (faked
 * here) and graded — by the test's key when it is the teacher's own test, by
 * the AI's own answers when it is not.
 */
class PhotoCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private QuestionSet $set;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.openrouter.key' => 'test-key', 'credits.photo_check_per_page' => 2]);
        $this->teacher = User::factory()->create(['credits' => 20]);
        $this->set = QuestionSet::create([
            'user_id' => $this->teacher->id, 'group_id' => 'photo-g1', 'variant_number' => 1, 'title' => 'Kəsrlər',
            'language' => 'Azerbaijani', 'num_mcq' => 5, 'num_open' => 1, 'status' => 'completed', 'credits_spent' => 0,
        ]);
        $q = fn (array $a) => $this->set->questions()->create($a + ['points' => 1, 'position' => $this->set->questions()->count() + 1]);
        $q(['type' => 'mcq', 'prompt' => '1/2 + 1/4?', 'options' => ['2/6', '3/4', '1/8', '2/4'], 'answer' => '3/4']);
        $q(['type' => 'true_false', 'prompt' => '1/2 = 2/4', 'options' => ['Doğru', 'Yanlış'], 'answer' => 'Doğru']);
        $q(['type' => 'matching', 'prompt' => 'Uyğunlaşdırın', 'options' => [['l' => '1/2', 'r' => '0,5'], ['l' => '1/4', 'r' => '0,25'], ['l' => '3/4', 'r' => '0,75']], 'answer' => '']);
        $q(['type' => 'ordering', 'prompt' => 'Artan sıra', 'options' => ['1/4', '1/2', '3/4'], 'answer' => '']);
        $q(['type' => 'fill_blank', 'prompt' => '5/2 = ____', 'options' => [], 'answer' => '2.5']);
        $q(['type' => 'open', 'prompt' => 'İzah edin.', 'options' => [], 'answer' => 'Ortaq məxrəc.', 'points' => 3]);
    }

    /** What the AI says it read, as OpenRouter returns it. */
    private function reply(array $answers, string $quality = 'good', string $name = 'Leyla Əliyeva'): array
    {
        return ['model' => 'google/gemini-2.5-flash', 'choices' => [['message' => ['content' => json_encode([
            'student_name' => $name, 'quality' => $quality,
            'answers' => array_map(fn ($a) => $a + ['question' => '', 'correct_answer' => '', 'is_correct' => false, 'earned' => 0, 'max_points' => 1, 'confidence' => 0.95, 'note' => ''], $answers),
        ], JSON_UNESCAPED_UNICODE)]]]];
    }

    /** The right letters for matching and ordering, as printed (their shuffle). */
    private function printed(): array
    {
        $qs = $this->set->questions()->orderBy('position')->get();
        $L = ['A', 'B', 'C'];
        $m = array_flip($qs[2]->shuffledIndexes(3));
        $o = array_flip($qs[3]->shuffledIndexes(3));

        return [
            'match' => "1-{$L[$m[0]]}, 2-{$L[$m[1]]}, 3-{$L[$m[2]]}",
            'order' => "{$L[$o[0]]}=1, {$L[$o[1]]}=2, {$L[$o[2]]}=3",
        ];
    }

    private function start(?int $setId = null, ?string $title = null): array
    {
        return $this->actingAs($this->teacher, 'sanctum')
            ->postJson('/api/photo-checks', array_filter(['question_set_id' => $setId, 'title' => $title]))
            ->assertCreated()->json();
    }

    private function upload(int $checkId, int $pages = 1): array
    {
        $files = array_map(fn ($i) => UploadedFile::fake()->image("page$i.jpg", 1200, 1600), range(1, $pages));

        return $this->post("/api/photo-checks/{$checkId}/papers", ['pages' => $files], ['Accept' => 'application/json'])->assertCreated()->json();
    }

    public function test_a_paper_of_my_test_is_read_graded_by_the_key_and_lands_in_its_results(): void
    {
        $p = $this->printed();
        Http::fake(['*' => Http::response($this->reply([
            ['n' => 1, 'student_answer' => 'B'],
            ['n' => 2, 'student_answer' => 'B'], // wrong: Yanlış
            ['n' => 3, 'student_answer' => $p['match']],
            ['n' => 4, 'student_answer' => $p['order']],
            ['n' => 5, 'student_answer' => '2,5', 'is_correct' => true, 'confidence' => 0.9],
            ['n' => 6, 'student_answer' => 'Məxrəcləri bərabərləşdirmək', 'earned' => 2, 'confidence' => 0.6],
        ]))]);

        $check = $this->start($this->set->id);
        $this->assertTrue($check['by_key']);
        $paper = $this->upload($check['id'], 2);

        $shown = $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0');
        $this->assertSame(PhotoPaper::READY, $shown['status']);
        $this->assertSame('Leyla Əliyeva', $shown['student_name'], 'the name written on the paper');
        $earned = array_column($shown['items'], 'earned', 'n');
        $this->assertEquals([1 => 1, 2 => 0, 3 => 1, 4 => 1, 5 => 1, 6 => 2], $earned);
        $this->assertEquals(6.0, $shown['score']);
        $this->assertEquals(8.0, $shown['max_score']);
        $this->assertSame(1, $shown['unsure'], 'the shakily read written answer is flagged');
        $this->assertSame('key', $shown['items'][4]['by'], '"2,5" for "2.5" is now accepted by the key itself (decimal comma)');
        $this->assertSame(16, $this->teacher->fresh()->credits, '2 pages × 2 credits');

        // In the test's results, like an online attempt; never open online.
        $quiz = Quiz::where('photo', true)->firstOrFail();
        $results = $this->getJson("/api/quizzes/{$quiz->id}")->assertOk()->json();
        $this->assertSame('Leyla Əliyeva', $results['submissions'][0]['student_name']);
        $this->assertEquals(6.0, $results['submissions'][0]['total']);
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'X'])->assertForbidden();
        $this->actingAs($this->teacher, 'sanctum');

        // The teacher corrects: question 2 was really A; the written answer is worth 3.
        $fixed = $this->patchJson("/api/photo-checks/{$check['id']}/papers/{$paper['id']}", ['items' => [['n' => 2, 'student_answer' => 'A'], ['n' => 6, 'earned' => 3]]])->assertOk()->json();
        $this->assertEquals(8.0, $fixed['score']);
        $this->assertEquals(8.0, $this->getJson("/api/quizzes/{$quiz->id}")->json('submissions.0.total'));

        // A second check of the same test adds to the same results.
        $this->start($this->set->id);
        $this->assertSame(1, Quiz::where('photo', true)->count());
    }

    public function test_a_test_made_elsewhere_is_graded_by_the_ais_own_answers(): void
    {
        Http::fake(['*' => Http::response($this->reply([
            ['n' => 1, 'question' => '7 × 8 = ?', 'student_answer' => '56', 'correct_answer' => '56', 'is_correct' => true, 'earned' => 1],
            ['n' => 2, 'question' => 'Paytaxt?', 'student_answer' => 'Gəncə', 'correct_answer' => 'Bakı', 'is_correct' => false, 'earned' => 0],
            ['n' => 3, 'question' => 'İzah', 'student_answer' => '...', 'correct_answer' => '...', 'earned' => 9, 'max_points' => 2],
        ], name: ''))]);

        $check = $this->start(title: 'Köhnə yazılı');
        $this->assertFalse($check['by_key']);
        $this->upload($check['id']);
        $paper = $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0');
        $this->assertSame(['ai', 'ai', 'ai'], array_column($paper['items'], 'by'));
        $this->assertEquals(3.0, $paper['score'], 'the AI\'s 9 out of 2 is kept to 2');
        $this->assertEquals(4.0, $paper['max_score']);
        $this->assertNull($paper['student_name']);
        $this->assertSame(0, Quiz::where('photo', true)->count(), 'no results page for a test made elsewhere');
    }

    public function test_a_poor_photo_is_read_again_by_the_stronger_model(): void
    {
        config(['services.openrouter.vision_strong_model' => 'strong/model']);
        Http::fake(['*' => Http::sequence()
            ->push($this->reply([['n' => 1, 'student_answer' => '', 'confidence' => 0.2]], 'poor'))
            ->push($this->reply([['n' => 1, 'student_answer' => 'B']]))]);

        $check = $this->start($this->set->id);
        $this->upload($check['id']);
        $paper = $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0');
        $this->assertSame('B', $paper['items'][0]['student_answer']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['model'] === 'strong/model');
    }

    public function test_a_failed_reading_charges_nothing_and_can_be_retried(): void
    {
        // Two failed calls (the job tries twice), then the retry succeeds.
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['message' => 'overloaded']], 503)
            ->push(['error' => ['message' => 'overloaded']], 503)
            ->push($this->reply([['n' => 1, 'student_answer' => 'B']]))
            ->push($this->reply([['n' => 1, 'student_answer' => 'B']]))]); // the half-read paper is asked again of the stronger model
        $check = $this->start($this->set->id);
        $paper = $this->upload($check['id']);
        $shown = $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0');
        $this->assertSame(PhotoPaper::FAILED, $shown['status']);
        $this->assertNotNull($shown['error']);
        $this->assertSame(20, $this->teacher->fresh()->credits);

        $this->postJson("/api/photo-checks/{$check['id']}/papers/{$paper['id']}/retry")->assertOk();
        $this->assertSame(PhotoPaper::READY, $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0.status'));
    }

    public function test_not_enough_credits_or_someone_elses_check_is_refused(): void
    {
        $this->teacher->update(['credits' => 1]);
        $check = $this->start($this->set->id);
        $this->post("/api/photo-checks/{$check['id']}/papers", ['pages' => [UploadedFile::fake()->image('p.jpg')]], ['Accept' => 'application/json'])->assertStatus(402);

        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->getJson("/api/photo-checks/{$check['id']}")->assertNotFound();
        $this->postJson('/api/photo-checks', ['question_set_id' => $this->set->id])->assertNotFound();
    }

    public function test_page_photos_are_deleted_after_the_keeping_period_grades_stay(): void
    {
        Http::fake(['*' => Http::response($this->reply([['n' => 1, 'student_answer' => 'B']]))]);
        $check = $this->start($this->set->id);
        $paper = $this->upload($check['id']);
        $this->get("/api/photo-checks/{$check['id']}/papers/{$paper['id']}/pages/1")->assertOk();

        $this->travel(91)->days();
        $this->artisan('photo:prune')->assertSuccessful();
        $this->get("/api/photo-checks/{$check['id']}/papers/{$paper['id']}/pages/1")->assertNotFound();
        $this->assertSame(PhotoPaper::READY, $this->getJson("/api/photo-checks/{$check['id']}")->json('papers.0.status'));
    }
}
