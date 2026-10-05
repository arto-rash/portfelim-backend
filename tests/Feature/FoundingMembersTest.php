<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use App\Notifications\CompleteProfileReminder;
use App\Notifications\FoundingMemberWelcome;
use App\Services\FoundingMembers;
use App\Support\Credits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The Teachers' Day offer: the first teachers to publish a profile get a
 * founding number and never pay for the AI tools.
 */
class FoundingMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function publishable(): array
    {
        return [
            'headline' => 'Math teacher',
            'phone' => '+994 50 111 22 33',
            'subjects' => ['riyaziyyat'],
            'grades' => ['9'],
            'rates' => [['mode' => 'online', 'price_azn' => 20]],
            'is_public' => true,
        ];
    }

    private function publish(User $teacher): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', $this->publishable())
            ->assertOk();
    }

    public function test_publishing_claims_the_next_number_and_mails_once(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->publish($first)->assertJsonPath('founding_member_no', 1);
        $this->publish($second)->assertJsonPath('founding_member_no', 2);

        // Saving the published profile again keeps the number and sends nothing new.
        $this->publish($first)->assertJsonPath('founding_member_no', 1);

        Notification::assertSentToTimes($first, FoundingMemberWelcome::class, 1);
        Notification::assertSentToTimes($second, FoundingMemberWelcome::class, 1);
        $this->actingAs($first, 'sanctum')->getJson('/api/me')->assertJsonPath('founding_member_no', 1);
    }

    public function test_saving_a_draft_claims_nothing(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['headline' => 'Still writing'])
            ->assertOk()
            ->assertJsonPath('founding_member_no', null);

        Notification::assertNothingSent();
    }

    public function test_admins_and_excluded_accounts_never_take_a_spot(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $team = User::factory()->create();
        config(['founding.excluded_user_ids' => [$team->id]]);

        $this->publish($admin)->assertJsonPath('founding_member_no', null);
        $this->publish($team)->assertJsonPath('founding_member_no', null);

        $this->assertSame(0, FoundingMembers::spots()['taken']);
        Notification::assertNothingSent();
    }

    public function test_spots_run_out_at_the_limit(): void
    {
        config(['founding.limit' => 2]);
        [$a, $b, $c] = User::factory()->count(3)->create();

        $this->publish($a);
        $this->publish($b);
        $this->publish($c)->assertJsonPath('founding_member_no', null);

        $this->getJson('/api/public/founding-spots')
            ->assertOk()
            ->assertExactJson(['limit' => 2, 'taken' => 2, 'left' => 0]);
    }

    public function test_founding_teachers_pay_nothing_once_billing_resumes(): void
    {
        config(['credits.free' => false]);
        $founder = User::factory()->create(['founding_member_no' => 1]);
        $other = User::factory()->create();

        $this->assertSame(0, Credits::cost(10, $founder));
        $this->assertSame(10, Credits::cost(10, $other));
        $this->assertSame(10, Credits::cost(10));
    }

    public function test_backfill_numbers_existing_public_profiles_in_creation_order(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $later = User::factory()->create();
        $earlier = User::factory()->create();
        $hidden = User::factory()->create();

        $profile = fn (User $u, string $slug, bool $public, int $daysAgo) => TeacherProfile::create(['user_id' => $u->id, 'slug' => $slug, 'is_public' => $public])
            ->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        $profile($admin, 'admin', true, 9);
        $profile($later, 'later', true, 1);
        $profile($earlier, 'earlier', true, 5);
        $profile($hidden, 'hidden', false, 3);

        $this->artisan('founding:backfill', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, FoundingMembers::spots()['taken']);

        $this->artisan('founding:backfill')->assertSuccessful();
        $this->assertSame(1, $earlier->fresh()->founding_member_no);
        $this->assertSame(2, $later->fresh()->founding_member_no);
        $this->assertNull($admin->fresh()->founding_member_no);
        $this->assertNull($hidden->fresh()->founding_member_no);
        Notification::assertSentTo([$earlier, $later], FoundingMemberWelcome::class);

        // Running it again changes nothing and mails nobody new.
        $this->artisan('founding:backfill')->assertSuccessful();
        Notification::assertSentToTimes($earlier, FoundingMemberWelcome::class, 1);
    }

    public function test_numbers_can_be_assigned_quietly_and_welcomed_later_exactly_once(): void
    {
        $teacher = User::factory()->create();
        TeacherProfile::create(['user_id' => $teacher->id, 'slug' => 't', 'is_public' => true]);

        $this->artisan('founding:backfill', ['--no-mail' => true])->assertSuccessful();
        $this->assertSame(1, $teacher->fresh()->founding_member_no);
        Notification::assertNothingSent();

        $this->artisan('founding:welcome')->assertSuccessful();
        $this->artisan('founding:welcome')->assertSuccessful();
        Notification::assertSentToTimes($teacher, FoundingMemberWelcome::class, 1);
        $this->assertNotNull($teacher->fresh()->founding_welcomed_at);
    }

    public function test_remind_mails_only_teachers_without_a_published_profile(): void
    {
        $published = User::factory()->create();
        TeacherProfile::create(['user_id' => $published->id, 'slug' => 'pub', 'is_public' => true]);
        $draft = User::factory()->create();
        TeacherProfile::create(['user_id' => $draft->id, 'slug' => 'draft', 'is_public' => false]);
        $noProfile = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $student = User::factory()->student()->create();

        $this->artisan('founding:remind', ['--dry-run' => true])->assertSuccessful();
        Notification::assertNothingSent();

        $this->artisan('founding:remind')->assertSuccessful();
        Notification::assertSentTo([$draft, $noProfile], CompleteProfileReminder::class);
        Notification::assertNotSentTo([$published, $admin, $student], CompleteProfileReminder::class);
    }

    public function test_the_mails_render_in_azerbaijani_with_the_number(): void
    {
        $teacher = User::factory()->create(['name' => 'Aysel', 'founding_member_no' => 7]);
        TeacherProfile::create(['user_id' => $teacher->id, 'slug' => 'aysel', 'is_public' => true]);

        $welcome = (new FoundingMemberWelcome)->toMail($teacher);
        $this->assertStringContainsString('7 nömrəli', $welcome->subject);
        $this->assertStringContainsString('/teacher/aysel', implode(' ', $welcome->outroLines));

        $reminder = (new CompleteProfileReminder(17))->toMail($teacher);
        $this->assertStringContainsString('17 yer', implode(' ', $reminder->introLines));
        $this->assertStringEndsWith('/onboarding', $reminder->actionUrl);
    }
}
