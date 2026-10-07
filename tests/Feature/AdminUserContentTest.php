<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The admin user page sees everything a user made, edits their public
 * profile's own fields, and can open the app as them without leaving traces.
 */
class AdminUserContentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function exam(User $teacher, string $group, int $variant, string $title = 'Köklər'): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => $teacher->id, 'group_id' => $group, 'variant_number' => $variant,
            'title' => $title, 'subject' => 'Riyaziyyat', 'grade' => '9', 'language' => 'Azerbaijani',
            'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0,
        ]);
        $set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => 'Q', 'options' => ['a', 'b'], 'answer' => 'a', 'points' => 1]);

        return $set;
    }

    public function test_content_lists_what_the_user_made_grouped_with_times(): void
    {
        $teacher = User::factory()->create();
        $group = (string) Str::uuid();
        $this->exam($teacher, $group, 1);
        $this->exam($teacher, $group, 2);
        $this->exam($teacher, (string) Str::uuid(), 1, 'Sınaq');
        $this->exam(User::factory()->create(), (string) Str::uuid(), 1, 'Not theirs');
        AnalyticsEvent::create([
            'site' => 'app', 'event' => 'pageview', 'path' => '/register', 'visitor_hash' => 'v', 'session_id' => 's',
            'user_id' => $teacher->id, 'utm_source' => 'ig', 'day' => '2026-10-07', 'occurred_at' => Carbon::parse('2026-10-07 09:00:00'),
        ]);

        $res = $this->actingAs($this->admin(), 'sanctum')->getJson("/api/admin/users/{$teacher->id}/content")->assertOk();

        $this->assertCount(2, $res->json('exams'));
        $this->assertEqualsCanonicalizing(['Köklər', 'Sınaq'], array_column($res->json('exams'), 'title'));
        $roots = collect($res->json('exams'))->firstWhere('title', 'Köklər');
        $this->assertSame([1, 2], array_column($roots['variants'], 'variant_number'));
        $this->assertSame(1, $roots['variants'][0]['questions']);
        $this->assertNotNull($roots['created_at']);
        $this->assertSame('/register', $res->json('visits.0.landing'));
        $this->assertSame('ig', $res->json('visits.0.utm_source'));
        $this->assertSame([], $res->json('materials'));

        $this->actingAs($teacher, 'sanctum')->getJson("/api/admin/users/{$teacher->id}/content")->assertForbidden();
    }

    public function test_admin_edits_the_public_profile_fields_with_the_owners_rules(): void
    {
        $teacher = User::factory()->create(['name' => 'Arzu Rustamova']);
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/teacher-profile", ['headline' => 'Riyaziyyat müəllimi', 'slug' => 'arzu', 'whatsapp' => '+994 50 123 45 67'])
            ->assertOk()
            ->assertJsonPath('teacher_profile.headline', 'Riyaziyyat müəllimi')
            ->assertJsonPath('teacher_profile.slug', 'arzu')
            ->assertJsonPath('teacher_profile.contacts.whatsapp', '+994 50 123 45 67');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/teacher-profile", ['slug' => 'Not A Slug', 'phone' => '12'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug', 'phone']);

        // Publishing an incomplete profile is refused and nothing is kept.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/teacher-profile", ['is_public' => true, 'headline' => 'Changed'])
            ->assertStatus(422);
        $this->assertFalse((bool) $teacher->teacherProfile->fresh()->is_public);
        $this->assertSame('Riyaziyyat müəllimi', $teacher->teacherProfile->fresh()->headline);

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/teacher-profile", ['headline' => 'x'])
            ->assertForbidden();
    }

    public function test_log_in_as_opens_the_users_own_content_and_leaves_no_trace(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create(['last_seen_at' => null]);
        $set = $this->exam($teacher, (string) Str::uuid(), 1);

        $token = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$teacher->id}/impersonate")
            ->assertOk()
            ->json('token');
        $this->app['auth']->forgetGuards();

        $as = ['Authorization' => "Bearer {$token}"];
        $this->getJson("/api/question-sets/{$set->id}", $as)->assertOk();
        $this->getJson('/api/me', $as)
            ->assertJsonPath('id', $teacher->id)
            ->assertJsonPath('impersonated_by.id', $admin->id)
            ->assertJsonPath('analytics_ignore', true);
        $this->postJson('/api/analytics/collect', ['site' => 'app', 'path' => '/dashboard'], $as + ['User-Agent' => 'Mozilla/5.0 (Macintosh) Chrome/126.0 Safari/537.36'])
            ->assertNoContent();

        $this->assertNull($teacher->fresh()->last_seen_at);
        $this->assertSame(0, AnalyticsEvent::count());

        // The user's own session doesn't carry the banner.
        $own = $teacher->createToken('api')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$own}"])->assertJsonPath('impersonated_by', null);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/impersonation/stop', [], ['Authorization' => "Bearer {$own}"])->assertStatus(422);

        // Stopping deletes only the impersonation token.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/impersonation/stop', [], $as)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $as)->assertUnauthorized();
        $this->assertSame(1, $teacher->tokens()->count());
    }

    public function test_log_in_as_is_admin_only_refuses_admins_and_expires(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')->postJson("/api/admin/users/{$admin->id}/impersonate")->assertForbidden();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/users/'.$this->admin()->id.'/impersonate')->assertForbidden();

        $token = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$teacher->id}/impersonate")->json('token');
        $this->app['auth']->forgetGuards();

        $this->travel(3)->hours();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }
}
