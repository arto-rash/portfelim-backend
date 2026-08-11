<?php

namespace Tests\Feature;

use App\Models\CustomSubject;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Subjects a teacher adds because the curated list did not have one.
 *
 * The interesting cases are Azerbaijani: casing is not the Latin default, and
 * Str::slug on its own drops ə and ı entirely.
 */
class CustomSubjectTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(): User
    {
        return User::factory()->create(['role' => 'teacher']);
    }

    public function test_label_is_capitalised(): void
    {
        $this->assertSame('Şahmat', CustomSubject::capitalise('şahmat'));
        $this->assertSame('Şahmat', CustomSubject::capitalise('  şahmat  '));
        $this->assertSame('Robototexnika', CustomSubject::capitalise('robototexnika'));
    }

    public function test_azerbaijani_dotted_and_dotless_i_capitalise_correctly(): void
    {
        // The Latin default gets both of these wrong: i -> I and ı -> İ.
        $this->assertSame('İqtisadiyyat', CustomSubject::capitalise('iqtisadiyyat'));
        $this->assertSame('Iğdır', CustomSubject::capitalise('ığdır'));
    }

    public function test_rest_of_the_label_is_left_as_typed(): void
    {
        // Title-casing would mangle both of these.
        $this->assertSame('Qrafik dizayn', CustomSubject::capitalise('qrafik dizayn'));
        $this->assertSame('IT dəstək', CustomSubject::capitalise('IT dəstək'));
    }

    public function test_capitals_inside_the_label_are_preserved(): void
    {
        // Only the first character is ever touched. Title-casing would wreck
        // every one of these, and they are exactly the sort of thing a teacher
        // adds when the curated list does not have it.
        $this->assertSame('3D modelləşdirmə', CustomSubject::capitalise('3D modelləşdirmə'));
        $this->assertSame('IT dəstək', CustomSubject::capitalise('IT dəstək'));
        $this->assertSame('C++ proqramlaşdırma', CustomSubject::capitalise('C++ proqramlaşdırma'));
        $this->assertSame('SAT hazırlığı', CustomSubject::capitalise('SAT hazırlığı'));
    }

    public function test_a_label_starting_with_a_digit_is_left_alone(): void
    {
        $this->assertSame('3D print', CustomSubject::capitalise('3D print'));
        $this->assertSame('3d-print', CustomSubject::slugify('3D print'));
    }

    public function test_inner_whitespace_is_collapsed(): void
    {
        $this->assertSame('Qrafik dizayn', CustomSubject::capitalise("qrafik \n  dizayn"));
    }

    public function test_slug_folds_azerbaijani_letters_instead_of_dropping_them(): void
    {
        // Str::slug alone turns "Ədəbiyyat" into "dbiyyat".
        $this->assertSame('edebiyyat', CustomSubject::slugify('Ədəbiyyat'));
        $this->assertSame('sahmat', CustomSubject::slugify('Şahmat'));
        $this->assertSame('igdir', CustomSubject::slugify('Iğdır'));
        $this->assertSame('qrafik-dizayn', CustomSubject::slugify('Qrafik dizayn'));
    }

    public function test_typing_an_existing_builtin_subject_reuses_it(): void
    {
        $slug = CustomSubject::slugFor('riyaziyyat');

        $this->assertSame('riyaziyyat', $slug);
        $this->assertSame(0, CustomSubject::count(), 'must not duplicate a curated subject');
    }

    public function test_teacher_can_add_a_subject_and_it_becomes_filterable(): void
    {
        $user = $this->teacher();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'headline' => 'Chess coach',
                'new_subjects' => ['şahmat'],
            ])
            ->assertOk()
            ->assertJsonPath('subjects', ['sahmat']);

        // It joins the shared vocabulary, capitalised...
        $this->getJson('/api/public/taxonomy')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'sahmat', 'label' => 'Şahmat']);

        // ...and the directory can filter on it.
        TeacherProfile::where('user_id', $user->id)->update(['is_public' => true]);

        $this->getJson('/api/public/teachers?subject=sahmat')
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_two_teachers_adding_the_same_subject_share_one_entry(): void
    {
        foreach (['şahmat', 'Şahmat'] as $typed) {
            $this->actingAs($this->teacher(), 'sanctum')
                ->patchJson('/api/teacher-profile', ['new_subjects' => [$typed]])
                ->assertOk();
        }

        $this->assertSame(1, CustomSubject::where('slug', 'sahmat')->count());
    }

    public function test_new_subjects_merge_with_picked_ones(): void
    {
        $this->actingAs($this->teacher(), 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'subjects' => ['riyaziyyat'],
                'new_subjects' => ['şahmat'],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'subjects');
    }

    public function test_rubbish_input_is_rejected(): void
    {
        $this->actingAs($this->teacher(), 'sanctum')
            ->patchJson('/api/teacher-profile', ['new_subjects' => ['x']])
            ->assertStatus(422);

        $this->actingAs($this->teacher(), 'sanctum')
            ->patchJson('/api/teacher-profile', ['new_subjects' => [str_repeat('a', 61)]])
            ->assertStatus(422);
    }

    public function test_a_label_that_folds_to_nothing_is_dropped_not_stored(): void
    {
        $this->actingAs($this->teacher(), 'sanctum')
            ->patchJson('/api/teacher-profile', ['new_subjects' => ['!!!', '???']])
            ->assertOk()
            ->assertJsonPath('subjects', []);

        $this->assertSame(0, CustomSubject::count());
    }
}
