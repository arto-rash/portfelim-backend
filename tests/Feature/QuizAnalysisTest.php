<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** What a quiz's results say: the class, each question, the traps, the broken keys, the skills; and the Excel file. */
class QuizAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Quiz $quiz;

    /** @var array<string, Question> */
    private array $q = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $group = (string) Str::uuid();
        $set = QuestionSet::create([
            'user_id' => $this->teacher->id, 'group_id' => $group, 'variant_number' => 1, 'title' => 'Fractions',
            'language' => 'English', 'num_mcq' => 3, 'num_open' => 1, 'status' => 'completed', 'credits_spent' => 0,
        ]);
        $this->q['easy'] = $set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => '1/2 + 1/2?', 'options' => ['1', '2', '1/4', '0'], 'answer' => '1', 'points' => 1, 'meta' => ['skill' => 'Adding fractions']]);
        $this->q['trap'] = $set->questions()->create(['type' => 'mcq', 'position' => 2, 'prompt' => '1/2 + 1/3?', 'options' => ['5/6', '2/5', '1/6', '2/6'], 'answer' => '5/6', 'points' => 1, 'meta' => ['skill' => 'Adding fractions']]);
        // The key is wrong: 2/4 is not the simplest form — strong students answer 1/2.
        $this->q['broken'] = $set->questions()->create(['type' => 'mcq', 'position' => 3, 'prompt' => 'Simplify 2/4', 'options' => ['1/2', '2/4', '4/2', '1/4'], 'answer' => '2/4', 'points' => 1, 'meta' => ['skill' => 'Simplifying']]);
        $this->q['open'] = $set->questions()->create(['type' => 'open', 'position' => 4, 'prompt' => 'Explain.', 'options' => [], 'answer' => 'Common denominator.', 'points' => 2]);

        $this->quiz = Quiz::create(['user_id' => $this->teacher->id, 'group_id' => $group, 'title' => 'Fractions quiz', 'code' => 'FRAC01', 'is_open' => true]);

        // Ten students, strongest first. Everyone gets the easy one; most fall for 2/5;
        // the strong ones answer 1/2 to the broken question, the weak ones copy 2/4.
        $rows = [
            // easy, trap, broken, open grade
            [0, 0, 0, 2], [0, 0, 0, 2], [0, 0, 0, 2], [0, 1, 0, 2], [0, 1, 0, 1],
            [0, 1, 1, 1], [0, 1, 1, 0], [0, 1, 1, 0], [0, 1, 1, null], [1, 1, 1, null],
        ];
        foreach ($rows as $i => [$easy, $trap, $broken, $open]) {
            $sub = QuizSubmission::create([
                'quiz_id' => $this->quiz->id, 'question_set_id' => $set->id, 'token' => (string) Str::uuid(),
                'student_name' => 'Student '.($i + 1), 'max_score' => 3,
                'answers' => [$this->q['easy']->id => $easy, $this->q['trap']->id => $trap, $this->q['broken']->id => $broken, $this->q['open']->id => 'text'],
                'grades' => $open === null ? null : [$this->q['open']->id => $open],
                'integrity' => ['leaves' => $i % 3],
            ]);
            $sub->forceFill(['submitted_at' => $sub->created_at->copy()->addMinutes(10 + $i), 'score' => 0])->save();
        }
    }

    private function analysis(): array
    {
        return $this->actingAs($this->teacher, 'sanctum')->getJson("/api/quizzes/{$this->quiz->id}/analysis")->assertOk()->json();
    }

    private function question(array $a, string $key): array
    {
        return collect($a['variants'][0]['questions'])->firstWhere('id', $this->q[$key]->id);
    }

    public function test_each_question_says_how_it_went(): void
    {
        $a = $this->analysis();

        $easy = $this->question($a, 'easy');
        $this->assertSame(90.0, (float) $easy['correct']);
        $this->assertSame([], $easy['flags']); // 90 % is not "too easy" (above 90 is)

        $trap = $this->question($a, 'trap');
        $this->assertSame(30.0, (float) $trap['correct']);
        $this->assertSame(1, $trap['trap'], 'most chose 2/5');
        $this->assertSame([3, 7, 0, 0], $trap['choices']);

        $broken = $this->question($a, 'broken');
        $this->assertContains('suspicious', $broken['flags']);
        $this->assertLessThan(0, $broken['discrimination']);

        // Open: only the graded eight count.
        $open = $this->question($a, 'open');
        $this->assertSame(8, $open['answered']);
        $this->assertSame(62.5, (float) $open['correct']);
    }

    public function test_the_class_and_its_skills(): void
    {
        $a = $this->analysis();
        $this->assertSame(10, $a['summary']['submitted']);
        $this->assertSame(10, array_sum($a['summary']['distribution']));
        $this->assertNotNull($a['summary']['median']);
        $this->assertSame(870, $a['summary']['median_seconds'], 'students took 10–19 minutes: the middle is 14½');
        $this->assertSame('Simplifying', $a['skills'][0]['skill'], 'weakest first');
        $this->assertSame('Adding fractions', $a['skills'][1]['skill']);
    }

    public function test_a_corrected_key_regrades_everyone(): void
    {
        $this->q['broken']->update(['answer' => '1/2']);
        $a = $this->analysis();
        $broken = $this->question($a, 'broken');
        $this->assertSame(50.0, (float) $broken['correct']);
        $this->assertNotContains('suspicious', $broken['flags']);

        $results = $this->getJson("/api/quizzes/{$this->quiz->id}")->json();
        $top = collect($results['submissions'])->firstWhere('student_name', 'Student 1');
        $this->assertEquals(3, $top['score']);
    }

    public function test_the_results_open_in_excel(): void
    {
        $response = $this->actingAs($this->teacher, 'sanctum')->withHeader('Accept-Language', 'az')->get("/api/quizzes/{$this->quiz->id}/export");
        $response->assertOk();
        $this->assertStringContainsString('fractions-quiz-netice.xlsx', $response->headers->get('Content-Disposition'));

        $file = $response->baseResponse->getFile()->getPathname();
        $copy = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        copy($file, $copy);
        $reader = new Reader;
        $reader->open($copy);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            $sheets[$sheet->getName()] = $rows;
        }
        $reader->close();

        $this->assertSame(['Şagirdlər', 'Suallar'], array_keys($sheets));
        $this->assertSame('Şagird', $sheets['Şagirdlər'][0][0]);
        $this->assertCount(11, $sheets['Şagirdlər']);
        $first = collect($sheets['Şagirdlər'])->first(fn ($r) => $r[0] === 'Student 1');
        $this->assertEquals([1, 1, 0, 2], array_slice($first, 4, 4), 'points per question, the open one graded');
        $this->assertCount(5, $sheets['Suallar']);
        $this->assertStringContainsString('2/5', $sheets['Suallar'][2][6]);
        $this->assertStringContainsString('yoxlayın', $sheets['Suallar'][3][7]);
    }
}
