<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicOrgTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_page_shows_open_jobs_and_public_teachers_only(): void
    {
        $org = Organization::factory()->create(['about' => 'A fine school.']);

        // Jobs: one open, one closed, one expired — only the open one shows.
        $org->jobPosts()->create(['user_id' => $org->owner_id, 'title' => 'Open job', 'description' => 'x']);
        $org->jobPosts()->create(['user_id' => $org->owner_id, 'title' => 'Closed job', 'description' => 'x', 'status' => 'closed']);
        $org->jobPosts()->create(['user_id' => $org->owner_id, 'title' => 'Expired job', 'description' => 'x', 'expires_at' => now()->subDay()]);

        // Members: one with a public profile, one private, one with none.
        $public = User::factory()->create(['name' => 'Public Teacher']);
        TeacherProfile::create(['user_id' => $public->id, 'slug' => 'public-teacher', 'headline' => 'Maths', 'is_public' => true]);
        $private = User::factory()->create();
        TeacherProfile::create(['user_id' => $private->id, 'slug' => 'private-teacher', 'is_public' => false]);
        $bare = User::factory()->create();
        $org->members()->attach([$public->id, $private->id, $bare->id]);

        $response = $this->getJson("/api/public/orgs/{$org->slug}")->assertOk();

        $this->assertSame($org->name, $response->json('name'));
        $this->assertSame('A fine school.', $response->json('about'));
        $this->assertCount(1, $response->json('jobs'));
        $this->assertSame('Open job', $response->json('jobs.0.title'));
        $this->assertCount(1, $response->json('teachers'));
        $this->assertSame('public-teacher', $response->json('teachers.0.slug'));
        // 3 attached members + the owner.
        $this->assertSame(4, $response->json('members_count'));
    }

    public function test_unknown_slug_404s(): void
    {
        $this->getJson('/api/public/orgs/nope')->assertNotFound();
    }

    public function test_admin_uploads_and_removes_logo(): void
    {
        Storage::fake('local');
        $org = Organization::factory()->create();

        $this->actingAs($org->owner, 'sanctum')
            ->post("/api/org/{$org->id}/logo", ['file' => UploadedFile::fake()->image('logo.png')])
            ->assertOk()
            ->assertJsonPath('has_logo', true);

        $path = $org->fresh()->logo_path;
        Storage::disk('local')->assertExists($path);

        // Public logo route streams it.
        $this->get("/api/public/orgs/{$org->slug}/logo")->assertOk();

        $this->actingAs($org->owner, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/logo")
            ->assertOk()
            ->assertJsonPath('has_logo', false);

        Storage::disk('local')->assertMissing($path);
        $this->get("/api/public/orgs/{$org->slug}/logo")->assertNotFound();
    }

    public function test_plain_member_cannot_upload_logo(): void
    {
        Storage::fake('local');
        $org = Organization::factory()->create();
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);

        $this->actingAs($member, 'sanctum')
            ->post("/api/org/{$org->id}/logo", ['file' => UploadedFile::fake()->image('logo.png')])
            ->assertNotFound();
    }
}
