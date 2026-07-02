<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicTeacherTest extends TestCase
{
    use RefreshDatabase;

    private function makeProfile(array $attrs = [], ?User $user = null): TeacherProfile
    {
        $user ??= User::factory()->create();

        return TeacherProfile::create(array_merge([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => 'Math teacher',
            'is_public' => true,
        ], $attrs));
    }

    public function test_directory_lists_only_public_profiles(): void
    {
        $this->makeProfile(['headline' => 'Visible teacher']);
        $this->makeProfile(['is_public' => false, 'headline' => 'Hidden teacher']);

        $response = $this->getJson('/api/public/teachers')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Visible teacher', $response->json('data.0.headline'));
    }

    public function test_directory_search_matches_name_headline_subjects(): void
    {
        $user = User::factory()->create(['name' => 'Rashid Aliyev']);
        $this->makeProfile(['subjects' => ['Chemistry']], $user);
        $this->makeProfile(['headline' => 'Biology teacher']);

        $this->assertSame(1, $this->getJson('/api/public/teachers?q=rashid')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/teachers?q=chemis')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/teachers?q=biology')->json('total'));
        $this->assertSame(0, $this->getJson('/api/public/teachers?q=nomatch')->json('total'));
    }

    public function test_hidden_profile_404s_for_strangers_but_renders_for_owner(): void
    {
        $owner = User::factory()->create();
        $profile = $this->makeProfile(['is_public' => false], $owner);

        $this->getJson("/api/public/teachers/{$profile->slug}")->assertNotFound();

        $stranger = User::factory()->create();
        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/public/teachers/{$profile->slug}")
            ->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/public/teachers/{$profile->slug}")
            ->assertOk()
            ->assertJsonPath('is_public', false);
    }

    public function test_cv_streaming_respects_visibility(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $path = UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')->store('profiles/'.$owner->id, 'local');
        $profile = $this->makeProfile(['is_public' => false, 'cv_path' => $path, 'cv_original_name' => 'cv.pdf'], $owner);

        $this->get("/api/public/teachers/{$profile->slug}/cv")->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->get("/api/public/teachers/{$profile->slug}/cv")
            ->assertOk();

        $profile->update(['is_public' => true]);
        $this->get("/api/public/teachers/{$profile->slug}/cv")->assertOk();
    }

    public function test_avatar_is_served_regardless_of_visibility(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $path = UploadedFile::fake()->image('me.png')->store('profiles/'.$owner->id, 'local');
        $profile = $this->makeProfile(['is_public' => false, 'avatar_path' => $path], $owner);

        $this->get("/api/public/teachers/{$profile->slug}/avatar")->assertOk();
    }

    public function test_pagination_shape(): void
    {
        foreach (range(1, 15) as $i) {
            $this->makeProfile();
        }

        $response = $this->getJson('/api/public/teachers')->assertOk();

        $this->assertCount(12, $response->json('data'));
        $this->assertSame(15, $response->json('total'));
        $this->assertSame(2, $response->json('last_page'));
    }
}
