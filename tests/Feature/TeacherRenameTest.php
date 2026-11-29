<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherRenameTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(string $name, bool $public = true): array
    {
        $user = User::factory()->create(['name' => $name, 'role' => 'teacher', 'school' => 'Məktəb 5']);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => 'Riyaziyyat',
            'is_public' => $public,
        ]);

        return [$user, $profile];
    }

    public function test_rename_moves_link_and_old_link_still_opens(): void
    {
        [$user, $profile] = $this->teacher('Ali Mammadov');
        $this->assertSame('ali-mammadov', $profile->slug);

        $this->actingAs($user)
            ->patchJson('/api/profile', ['name' => 'Aysel Huseynova', 'school' => 'Məktəb 5'])
            ->assertOk()
            ->assertJsonPath('name', 'Aysel Huseynova');

        $this->assertSame('aysel-huseynova', $profile->fresh()->slug);
        $this->assertSame('Məktəb 5', $user->fresh()->school);

        // New and old links both open the same profile; the payload carries
        // the current link so the site can redirect.
        $this->getJson('/api/public/teachers/aysel-huseynova')->assertOk()->assertJsonPath('slug', 'aysel-huseynova');
        $this->getJson('/api/public/teachers/ali-mammadov')->assertOk()->assertJsonPath('slug', 'aysel-huseynova');
    }

    public function test_renaming_back_reclaims_own_old_link(): void
    {
        [$user, $profile] = $this->teacher('Ali Mammadov');

        $this->actingAs($user)->patchJson('/api/profile', ['name' => 'Aysel Huseynova'])->assertOk();
        $this->actingAs($user)->patchJson('/api/profile', ['name' => 'Ali Mammadov'])->assertOk();

        $this->assertSame('ali-mammadov', $profile->fresh()->slug);
        $this->getJson('/api/public/teachers/aysel-huseynova')->assertOk()->assertJsonPath('slug', 'ali-mammadov');
    }

    public function test_someone_elses_old_link_is_not_taken(): void
    {
        [$first] = $this->teacher('Ali Mammadov');
        $this->actingAs($first)->patchJson('/api/profile', ['name' => 'Aysel Huseynova'])->assertOk();

        // A new teacher named like the old link must not hijack it.
        [, $second] = $this->teacher('Ali Mammadov');
        $this->assertSame('ali-mammadov-2', $second->slug);
        $this->getJson('/api/public/teachers/ali-mammadov')->assertOk()->assertJsonPath('slug', 'aysel-huseynova');
    }

    public function test_same_name_keeps_link(): void
    {
        [$user, $profile] = $this->teacher('Ali Mammadov');
        $this->actingAs($user)->patchJson('/api/profile', ['name' => 'Ali Mammadov'])->assertOk();

        $this->assertSame('ali-mammadov', $profile->fresh()->slug);
        $this->assertDatabaseCount('teacher_profile_old_slugs', 0);
    }
}
