<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_is_created_on_first_access_with_unique_slug(): void
    {
        $a = User::factory()->create(['name' => 'Aysel Məmmədova']);
        $b = User::factory()->create(['name' => 'Aysel Məmmədova']);

        $slugA = $this->actingAs($a, 'sanctum')->getJson('/api/teacher-profile')->assertOk()->json('slug');
        $slugB = $this->actingAs($b, 'sanctum')->getJson('/api/teacher-profile')->assertOk()->json('slug');

        $this->assertNotSame($slugA, $slugB);
        $this->assertStringStartsWith($slugA, $slugB);

        // Re-access returns the same profile, not a new one.
        $this->actingAs($a, 'sanctum')->getJson('/api/teacher-profile')->assertJsonPath('slug', $slugA);
        $this->assertSame(1, TeacherProfile::where('user_id', $a->id)->count());
    }

    public function test_cannot_publish_empty_profile(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['is_public' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_public');

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['headline' => 'Math teacher', 'is_public' => true])
            ->assertOk()
            ->assertJsonPath('is_public', true);
    }

    public function test_profile_fields_update(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'headline' => 'Physics teacher',
                'bio' => '10 years of experience.',
                'subjects' => ['Physics', 'Math'],
                'location' => 'Baku',
            ])
            ->assertOk()
            ->assertJsonPath('subjects', ['Physics', 'Math'])
            ->assertJsonPath('location', 'Baku');
    }

    public function test_avatar_and_cv_upload_and_delete(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();

        $avatar = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/avatar', ['file' => UploadedFile::fake()->image('me.jpg')])
            ->assertOk()
            ->json('avatar_path');
        Storage::disk('local')->assertExists($avatar);

        $cv = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/cv', ['file' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')])
            ->assertOk()
            ->json('cv_path');
        Storage::disk('local')->assertExists($cv);

        $this->actingAs($teacher, 'sanctum')->deleteJson('/api/teacher-profile/avatar')->assertOk();
        $this->actingAs($teacher, 'sanctum')->deleteJson('/api/teacher-profile/cv')->assertOk();
        Storage::disk('local')->assertMissing($avatar);
        Storage::disk('local')->assertMissing($cv);
    }

    public function test_certificate_crud_removes_file_on_delete(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();

        $id = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/certificates', [
                'title' => 'CELTA',
                'issuer' => 'Cambridge',
                'issued_on' => '2024-05-01',
                'file' => UploadedFile::fake()->create('celta.pdf', 50, 'application/pdf'),
            ])
            ->assertCreated()
            ->json('id');

        $path = TeacherProfile::first()->certificates()->find($id)->file_path;
        Storage::disk('local')->assertExists($path);

        $this->actingAs($teacher, 'sanctum')
            ->deleteJson("/api/teacher-profile/certificates/{$id}")
            ->assertOk();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_experience_validation_and_current_clears_end_date(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/teacher-profile/experiences', [
                'workplace' => 'School 42',
                'position' => 'Teacher',
                'start_date' => '2022-09-01',
                'end_date' => '2021-01-01',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');

        $exp = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/teacher-profile/experiences', [
                'workplace' => 'School 42',
                'position' => 'Teacher',
                'start_date' => '2022-09-01',
                'end_date' => '2024-06-30',
                'is_current' => true,
            ])
            ->assertCreated();

        $this->assertNull($exp->json('end_date'));
    }

    public function test_other_roles_cannot_touch_teacher_profile(): void
    {
        $hirer = User::factory()->hirer()->create();

        $this->actingAs($hirer, 'sanctum')->getJson('/api/teacher-profile')->assertForbidden();
    }
}
