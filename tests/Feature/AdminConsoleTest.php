<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_overview_reports_platform_metrics(): void
    {
        User::factory()->count(2)->create(); // teachers
        User::factory()->staff()->create();
        User::factory()->student()->count(3)->create();

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/overview')
            ->assertOk();

        // 6 created above + the admin itself = 7.
        $this->assertSame(7, $response->json('users.total'));
        $this->assertSame(1, $response->json('users.staff'));
        $this->assertSame(3, $response->json('users.students'));
        $this->assertSame(1, $response->json('users.admins'));
        $this->assertSame(0, $response->json('premium.active'));
        $this->assertSame(5, $response->json('premium.price_azn'));
    }

    public function test_excluded_accounts_are_not_counted(): void
    {
        User::factory()->count(2)->create();
        $friend = User::factory()->create();
        $friend->forceFill(['exclude_from_stats' => true])->save();
        TeacherProfile::create(['user_id' => $friend->id, 'slug' => 'friend', 'is_public' => true]);

        $response = $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/overview')->assertOk();

        // 2 teachers + the admin; the friend is left out everywhere.
        $this->assertSame(3, $response->json('users.total'));
        $this->assertSame(3, $response->json('users.teachers'));
        $this->assertSame(0, $response->json('content.public_profiles'));
    }

    public function test_an_admin_can_mark_an_account_as_not_counted(): void
    {
        $friend = User::factory()->create();

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/admin/users/{$friend->id}", ['exclude_from_stats' => true])
            ->assertOk()
            ->assertJsonPath('user.exclude_from_stats', true);

        $this->assertTrue((bool) $friend->fresh()->exclude_from_stats);
    }

    public function test_users_can_be_sorted_by_last_seen(): void
    {
        $admin = $this->admin();
        $old = User::factory()->create(['name' => 'Old']);
        $old->forceFill(['last_seen_at' => now()->subDays(3)])->save();
        $recent = User::factory()->create(['name' => 'Recent']);
        $recent->forceFill(['last_seen_at' => now()->subHour()])->save();
        User::factory()->create(['name' => 'Never']);

        $names = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/users?sort=last_seen')
            ->assertOk()
            ->json('data.*.name');

        // The admin has never been seen either; never-seen accounts go last.
        $this->assertSame(['Recent', 'Old'], array_slice($names, 0, 2));
        $this->assertContains('Never', array_slice($names, 2));
    }

    public function test_users_list_filters_and_searches(): void
    {
        User::factory()->create(['name' => 'Findme Teacher', 'email' => 'find@example.com']);
        User::factory()->staff()->create(['name' => 'Some Staff']);
        $admin = $this->admin();

        $this->assertSame(1, $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?role=staff')->json('total'));
        $this->assertSame(1, $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=findme')->json('total'));
    }

    public function test_users_carry_their_profile_photo_when_they_have_one(): void
    {
        $withPhoto = User::factory()->create(['name' => 'Aa Photo']);
        TeacherProfile::create(['user_id' => $withPhoto->id, 'slug' => 'aa-photo', 'avatar_path' => 'avatars/a.jpg']);
        $noPhoto = User::factory()->create(['name' => 'Bb Nophoto']);
        TeacherProfile::create(['user_id' => $noPhoto->id, 'slug' => 'bb-nophoto']);
        $admin = $this->admin();

        $rows = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/users')->json('data'))->keyBy('id');
        $this->assertSame('aa-photo', $rows[$withPhoto->id]['avatar_slug']);
        $this->assertNull($rows[$noPhoto->id]['avatar_slug']);
        $this->assertNull($rows[$admin->id]['avatar_slug']);

        $this->getJson("/api/admin/users/{$withPhoto->id}")->assertJsonPath('user.avatar_slug', 'aa-photo');
        $recent = collect($this->getJson('/api/admin/overview')->json('recent_users'))->keyBy('id');
        $this->assertSame('aa-photo', $recent[$withPhoto->id]['avatar_slug']);
    }

    public function test_users_list_marks_public_profiles_and_takes_a_page_size(): void
    {
        $open = User::factory()->create();
        TeacherProfile::create(['user_id' => $open->id, 'slug' => 'open-one', 'is_public' => true]);
        $hidden = User::factory()->create();
        TeacherProfile::create(['user_id' => $hidden->id, 'slug' => 'hidden-one', 'is_public' => false]);
        User::factory()->count(12)->create();
        $admin = $this->admin();

        $rows = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?per_page=all')->json('data'))->keyBy('id');
        $this->assertCount(15, $rows);
        $this->assertTrue($rows[$open->id]['profile_public']);
        $this->assertFalse($rows[$hidden->id]['profile_public']);
        $this->assertFalse($rows[$admin->id]['profile_public']);

        $this->assertCount(10, $this->getJson('/api/admin/users?per_page=10')->json('data'));
        $this->assertSame(20, $this->getJson('/api/admin/users?per_page=7')->json('per_page'));
    }

    public function test_user_detail_reports_when_the_user_was_last_seen(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('user.last_seen_at', null);

        // A real bearer-token request, the way the app authenticates.
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('api')->plainTextToken;
        $this->withToken($token, 'Bearer')
            ->withHeader('User-Agent', 'TestBrowser/1.0')
            ->getJson('/api/me')
            ->assertOk();
        $this->app['auth']->forgetGuards();

        $response = $this->withoutToken()->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/users/{$user->id}")
            ->assertOk();

        $this->assertNotNull($response->json('user.last_seen_at'));
        $this->assertSame('127.0.0.1', $response->json('user.last_ip'));
        $this->assertSame('TestBrowser/1.0', $response->json('user.last_user_agent'));
    }

    public function test_admin_can_edit_a_users_account_fields(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'credits' => 20, 'email_verified_at' => now()]);
        $user->createToken('api');

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/admin/users/{$user->id}", [
                'name' => 'New Name',
                'email' => 'new@example.com',
                'role' => 'staff',
                'school' => 'School 9',
                'organization' => null,
                'referral_code' => 'abc123',
                'credits' => 35,
                'password' => 'brand-new-pass',
            ])
            ->assertOk();

        $this->assertSame('New Name', $response->json('user.name'));
        $this->assertSame('new@example.com', $response->json('user.email'));
        // A changed address is unconfirmed until someone confirms it.
        $this->assertNull($response->json('user.email_verified_at'));
        $this->assertSame('staff', $response->json('user.role'));
        $this->assertSame('ABC123', $response->json('user.referral_code'));
        $this->assertSame(35, $response->json('user.credits'));

        $user->refresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('brand-new-pass', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id, 'amount' => 15, 'description' => 'Admin adjustment', 'balance_after' => 35,
        ]);
    }

    public function test_admin_edit_is_partial_and_validated(): void
    {
        $user = User::factory()->create(['name' => 'Keep Me', 'credits' => 10]);
        User::factory()->create(['email' => 'taken@example.com']);
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$user->id}", ['email' => 'taken@example.com'])
            ->assertJsonValidationErrors('email');
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$user->id}", ['email' => 'typo@gmail'])
            ->assertJsonValidationErrors('email');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$user->id}", ['credits' => 4, 'email_verified' => true])
            ->assertOk()
            ->assertJsonPath('user.name', 'Keep Me')
            ->assertJsonPath('user.credits', 4);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('credit_transactions', ['user_id' => $user->id, 'amount' => -6]);
    }

    public function test_admin_cannot_remove_their_own_admin_flag_and_non_admins_cannot_edit(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$admin->id}", ['is_admin' => false])
            ->assertStatus(422);
        $this->assertTrue($admin->fresh()->is_admin);

        $other = User::factory()->create();
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->patchJson("/api/admin/users/{$other->id}", ['name' => 'Hacked'])
            ->assertForbidden();
    }

    public function test_user_detail_reports_the_whole_account(): void
    {
        $referrer = User::factory()->create(['name' => 'Referrer']);
        $user = User::factory()->create([
            'name' => 'Detailed Teacher',
            'email' => 'detail@example.com',
            'credits' => 42,
            'school' => 'School 5',
            'referred_by' => $referrer->id,
        ]);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'slug' => 'detailed-teacher',
            'headline' => 'Maths, patiently',
            'city' => 'baki',
            'is_public' => true,
            'phone' => '+994501112233',
        ]);
        $profile->rates()->create([
            'mode' => 'online', 'unit' => 'lesson', 'price_azn' => 40, 'duration_minutes' => 90,
        ]);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/admin/users/{$user->id}")
            ->assertOk();

        $this->assertSame('detail@example.com', $response->json('user.email'));
        $this->assertSame(42, $response->json('user.credits'));
        $this->assertSame('School 5', $response->json('user.school'));
        $this->assertSame('Referrer', $response->json('user.referred_by.name'));
        $this->assertTrue($response->json('user.has_password'));
        $this->assertFalse($response->json('user.google_linked'));

        $this->assertSame(0, $response->json('counts.exams'));
        $this->assertSame('detailed-teacher', $response->json('teacher_profile.slug'));
        $this->assertSame('Maths, patiently', $response->json('teacher_profile.headline'));
        // Contact details are hidden on the model; the admin view opts in.
        $this->assertSame('+994501112233', $response->json('teacher_profile.contacts.phone'));
        $this->assertSame('lesson', $response->json('teacher_profile.rates.0.unit'));
        $this->assertSame('26.67', $response->json('teacher_profile.rates.0.hourly_azn'));
    }

    public function test_user_detail_never_exposes_credentials(): void
    {
        $user = User::factory()->create(['google_id' => 'g-12345']);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/admin/users/{$user->id}")
            ->assertOk();

        $this->assertTrue($response->json('user.google_linked'));
        $body = $response->getContent();
        $this->assertStringNotContainsString('g-12345', $body);
        $this->assertStringNotContainsString($user->password, $body);
    }

    public function test_user_detail_is_admin_only(): void
    {
        $target = User::factory()->create();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson("/api/admin/users/{$target->id}")
            ->assertForbidden();
    }

    public function test_user_detail_404s_for_an_unknown_id(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/users/999999')
            ->assertNotFound();
    }

    public function test_admin_can_delete_a_regular_user_but_not_self_or_admins(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();
        $victim = User::factory()->create();

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$otherAdmin->id}")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$victim->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $victim->id]);
    }

    public function test_admin_can_list_and_delete_jobs(): void
    {
        $staff = User::factory()->staff()->create();
        $post = $staff->jobPosts()->create(['title' => 'Math teacher', 'description' => 'desc']);

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Math teacher');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/jobs/{$post->id}")->assertOk();
        $this->assertDatabaseMissing('job_posts', ['id' => $post->id]);
    }

    public function test_non_admins_are_forbidden(): void
    {
        foreach ([User::factory(), User::factory()->staff(), User::factory()->student()] as $factory) {
            $user = $factory->create();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/overview')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/users')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/jobs')->assertForbidden();
        }
    }
}
