<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Every question a teacher made: found, and reused by copying. */
class QuestionBankTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private QuestionSet $algebra;

    private QuestionSet $geography;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $this->algebra = $this->set($this->teacher, 'Kvadrat tənliklər', 'Riyaziyyat', '8', 2);
        $this->algebra->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => 'Tənliyin əsas köklərini tapın: $x^2 - 4 = 0$', 'options' => ['±2', '4', '0', '2'], 'answer' => '±2', 'points' => 1, 'meta' => ['skill' => 'Kvadrat tənlik'], 'figure' => ['v' => 1, 'kind' => 'graph']]);
        $this->algebra->questions()->create(['type' => 'open', 'position' => 2, 'prompt' => 'Diskriminantı izah edin.', 'options' => [], 'answer' => 'b²−4ac', 'points' => 2, 'meta' => ['skill' => 'Diskriminant']]);
        $this->geography = $this->set($this->teacher, 'Azərbaycan çayları', 'Coğrafiya', '7', 1);
        $this->geography->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => 'Ən uzun çay hansıdır?', 'options' => ['Kür', 'Araz', 'Samur'], 'answer' => 'Kür', 'points' => 1]);

        // Someone else's question never shows.
        $other = $this->set(User::factory()->create(), 'Başqasının testi', 'Riyaziyyat', '8', 1);
        $other->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => 'Əsas kök nədir?', 'options' => ['1', '2'], 'answer' => '1', 'points' => 1]);
    }

    private function set(User $user, string $title, string $subject, string $grade, int $variants): QuestionSet
    {
        $group = (string) Str::uuid();
        $first = null;
        for ($v = 1; $v <= $variants; $v++) {
            $set = QuestionSet::create([
                'user_id' => $user->id, 'group_id' => $group, 'variant_number' => $v, 'title' => $title, 'subject' => $subject,
                'grade' => $grade, 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 1, 'status' => 'completed', 'credits_spent' => 0,
            ]);
            $first ??= $set;
        }

        return $first;
    }

    private function bank(array $query = []): array
    {
        return $this->actingAs($this->teacher, 'sanctum')->getJson('/api/question-bank?'.http_build_query($query))->assertOk()->json();
    }

    public function test_search_finds_words_however_they_are_typed_and_only_mine(): void
    {
        $this->assertSame(3, $this->bank()['total']);
        // "esas kok" finds "əsas köklərini" — and not the other teacher's "Əsas kök".
        $found = $this->bank(['q' => 'esas kok']);
        $this->assertSame(1, $found['total']);
        $this->assertSame('Kvadrat tənliklər', $found['data'][0]['question_set']['title']);
        $this->assertArrayNotHasKey('search', $found['data'][0]);
        $this->assertSame(1, $this->bank(['q' => 'x^2'])['total'], 'formulas are searchable without their dollar signs');
        $this->assertSame(1, $this->bank(['q' => 'kur'])['total'], 'choices count');
    }

    public function test_filters_narrow_the_bank(): void
    {
        $this->assertSame(2, $this->bank(['subject' => 'Riyaziyyat'])['total']);
        $this->assertSame(1, $this->bank(['type' => 'open'])['total']);
        $this->assertSame(1, $this->bank(['figure' => 1])['total']);
        $this->assertSame(1, $this->bank(['skill' => 'Diskriminant'])['total']);

        $facets = $this->actingAs($this->teacher, 'sanctum')->getJson('/api/question-bank/facets')->json();
        $this->assertSame(['Coğrafiya', 'Riyaziyyat'], $facets['subjects']);
        $this->assertEqualsCanonicalizing(['Kvadrat tənlik', 'Diskriminant'], $facets['skills']);
    }

    public function test_questions_are_copied_into_a_test_and_stay_independent(): void
    {
        $river = $this->geography->questions()->first();
        $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/question-sets/{$this->algebra->id}/add-questions", ['question_ids' => [$river->id]])
            ->assertOk()
            ->assertJsonCount(3, 'questions');

        $copy = $this->algebra->questions()->reorder('position', 'desc')->first();
        $this->assertSame(3, $copy->position);
        $this->assertSame($river->id, $copy->meta['source_question_id']);
        $copy->update(['prompt' => 'Changed']);
        $this->assertSame('Ən uzun çay hansıdır?', $river->fresh()->prompt);
        $this->assertSame(1, $this->bank(['q' => 'changed'])['total'], 'the copy is searchable as edited');
    }

    public function test_a_new_test_from_chosen_questions_in_the_order_chosen(): void
    {
        $ids = [$this->geography->questions()->first()->id, $this->algebra->questions()->first()->id];
        $set = $this->actingAs($this->teacher, 'sanctum')
            ->postJson('/api/question-bank/new-set', ['title' => 'Qarışıq', 'question_ids' => $ids])
            ->assertCreated()->json();

        $this->assertSame('Qarışıq', $set['title']);
        $this->assertSame(['Ən uzun çay hansıdır?', 'Tənliyin əsas köklərini tapın: $x^2 - 4 = 0$'], array_column($set['questions'], 'prompt'));
        $this->assertSame([1, 2], array_column($set['questions'], 'position'));
        $this->assertSame('completed', $set['status']);
    }

    public function test_each_question_shows_once_and_not_what_the_test_already_has(): void
    {
        // A repeat of a question (the same text in another test) shows once.
        $this->algebra->questions()->create(['type' => 'mcq', 'position' => 3, 'prompt' => 'Ən uzun çay hansıdır?', 'options' => ['Kür', 'Araz', 'Samur'], 'answer' => 'Kür', 'points' => 1]);
        $this->assertSame(3, $this->bank()['total'], 'repeats show once');
        $this->assertSame(3, $this->actingAs($this->teacher, 'sanctum')->getJson('/api/question-bank/facets')->json('total'));

        $into = $this->bank(['exclude_set' => $this->algebra->id]);
        $this->assertSame(0, $into['total'], 'the test already has all three');
    }

    public function test_someone_elses_questions_cannot_be_taken(): void
    {
        $theirs = Question::where('prompt', 'Əsas kök nədir?')->first();
        $this->actingAs($this->teacher, 'sanctum')
            ->postJson('/api/question-bank/new-set', ['title' => 'X', 'question_ids' => [$theirs->id]])
            ->assertNotFound();
    }

    public function test_the_bank_is_browsed_test_by_test(): void
    {
        $tests = $this->actingAs($this->teacher, 'sanctum')->getJson('/api/question-bank/tests')->assertOk()->json();
        $this->assertEqualsCanonicalizing(['Kvadrat tənliklər', 'Azərbaycan çayları'], array_column($tests, 'title'), 'empty and other teachers\' tests left out');
        $this->assertSame(['Kvadrat tənliklər'], array_column($this->getJson('/api/question-bank/tests?subject=Riyaziyyat')->json(), 'title'));
        $this->assertSame([], $this->getJson("/api/question-bank/tests?subject=Riyaziyyat&exclude_set={$this->algebra->id}")->json());

        $one = $this->bank(['set' => $this->algebra->id]);
        $this->assertSame(['Tənliyin əsas köklərini tapın: $x^2 - 4 = 0$', 'Diskriminantı izah edin.'], array_column($one['data'], 'prompt'));
    }
}
