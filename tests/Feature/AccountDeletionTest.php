<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Notifications\AccountDeleted;
use App\Notifications\AccountDeletionScheduled;
use App\Notifications\UserLeft;
use App\Services\GoogleIdToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Delete my account": proven again by the owner, closed at once, cancelled
 * by signing back in within the grace period, purged for good after it —
 * files included — with other people's records left standing.
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
    }

    private function teacher(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['email' => 'mellim@example.com', 'password' => 'secret-pass-1'], $attrs));
    }

    private function deleteAs(User $user, array $body)
    {
        $token = $user->createToken('api')->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->deleteJson('/api/account', $body, ['Authorization' => "Bearer {$token}"]);
    }

    private function googleReturns(?array $claims): void
    {
        $this->app->instance(GoogleIdToken::class, new class($claims) extends GoogleIdToken
        {
            public function __construct(private ?array $claims) {}

            public function verify(string $credential): ?array
            {
                return $this->claims;
            }
        });
    }

    public function test_the_password_is_required_and_a_wrong_one_changes_nothing(): void
    {
        $user = $this->teacher();

        $this->deleteAs($user, [])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->deleteAs($user, ['password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertNull($user->fresh()->deletion_requested_at);
        Notification::assertNothingSent();
    }

    public function test_deleting_closes_the_account_at_once_and_says_when_it_goes(): void
    {
        config(['services.admin.signup_notify_emails' => ['team@example.com']]);
        $user = $this->teacher();
        $user->createToken('other-device');
        TeacherProfile::create(['user_id' => $user->id, 'slug' => 'leaving-teacher', 'headline' => 'Riyaziyyat', 'is_public' => true]);

        $this->deleteAs($user, ['password' => 'secret-pass-1'])->assertOk()->assertJsonStructure(['purge_at']);

        $user->refresh();
        $this->assertNotNull($user->deletion_requested_at);
        $this->assertSame(0, $user->tokens()->count(), 'every device is signed out');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/teachers/leaving-teacher')->assertNotFound();
        $this->assertSame([], array_column($this->getJson('/api/public/teachers')->json('data'), 'slug'));

        Notification::assertSentOnDemand(AccountDeletionScheduled::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'mellim@example.com');
        Notification::assertSentOnDemand(UserLeft::class);
    }

    public function test_a_google_only_account_confirms_with_its_own_google_account(): void
    {
        $user = $this->teacher(['password' => null, 'google_id' => 'g-1']);

        $this->googleReturns(['sub' => 'g-2', 'email' => 'someone@else.com', 'name' => 'X']);
        $this->deleteAs($user, ['credential' => 'x'])->assertStatus(422)->assertJsonValidationErrors('credential');
        $this->assertNull($user->fresh()->deletion_requested_at);

        $this->googleReturns(['sub' => 'g-1', 'email' => 'mellim@example.com', 'name' => 'M']);
        $this->deleteAs($user, ['credential' => 'x'])->assertOk();
        $this->assertNotNull($user->fresh()->deletion_requested_at);
    }

    public function test_an_admin_viewing_as_the_user_cannot_delete_them(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = $this->teacher();

        $token = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$user->id}/impersonate")->json('token');
        $this->app['auth']->forgetGuards();

        $this->deleteJson('/api/account', ['password' => 'secret-pass-1'], ['Authorization' => "Bearer {$token}"])->assertForbidden();
        $this->assertNull($user->fresh()->deletion_requested_at);
    }

    public function test_admins_cannot_delete_themselves_here(): void
    {
        $admin = $this->teacher(['is_admin' => true]);

        $this->deleteAs($admin, ['password' => 'secret-pass-1'])->assertStatus(422)->assertJsonValidationErrors('account');
    }

    public function test_an_organization_with_other_members_must_be_handed_over_first(): void
    {
        $user = $this->teacher();
        $org = Organization::factory()->create(['owner_id' => $user->id, 'name' => 'Bilik Mərkəzi']);
        $org->members()->attach(User::factory()->create()->id, ['org_role' => 'teacher', 'status' => Organization::MEMBER_ACTIVE]);

        $this->deleteAs($user, ['password' => 'secret-pass-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('account');
        $this->assertStringContainsString('Bilik Mərkəzi', $this->deleteAs($user, ['password' => 'secret-pass-1'])->json('errors.account.0'));

        // Alone in it: fine, the organization goes with the account later.
        $solo = $this->teacher(['email' => 'solo@example.com']);
        Organization::factory()->create(['owner_id' => $solo->id]);
        $this->deleteAs($solo, ['password' => 'secret-pass-1'])->assertOk();
    }

    public function test_signing_in_during_the_grace_period_takes_the_account_back(): void
    {
        $user = $this->teacher();
        $this->deleteAs($user, ['password' => 'secret-pass-1'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/login', ['email' => 'mellim@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->assertJsonPath('deletion_cancelled', true);

        $this->assertNull($user->fresh()->deletion_requested_at);
        $this->artisan('accounts:purge')->assertSuccessful();
        $this->travel(30)->days();
        $this->artisan('accounts:purge')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_a_suspension_still_stands_when_a_suspended_account_asked_to_be_deleted(): void
    {
        $user = $this->teacher(['deactivated_at' => now(), 'deletion_requested_at' => now()]);

        $this->postJson('/api/login', ['email' => 'mellim@example.com', 'password' => 'secret-pass-1'])->assertStatus(422);
        $this->assertNotNull($user->fresh()->deletion_requested_at);
    }

    public function test_after_the_grace_period_everything_goes_but_other_peoples_records(): void
    {
        $user = $this->teacher();
        $id = $user->id;
        Storage::disk('local')->put("profiles/{$id}/avatar.jpg", 'x');
        Storage::disk('local')->put("documents/{$id}/notes.pdf", 'x');
        Storage::disk('local')->put('profiles/999/keep.jpg', 'x');

        $set = QuestionSet::create(['user_id' => $id, 'title' => 'T', 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0]);
        $org = Organization::factory()->create(['owner_id' => $id]);
        Storage::disk('local')->put("orgs/{$org->id}/logo.png", 'x');
        DB::table('purchases')->insert(['user_id' => $id, 'kind' => 'credits', 'amount_azn' => 5, 'created_at' => now(), 'updated_at' => now()]);

        // As a student, they answered another teacher's test.
        $other = User::factory()->create();
        $otherSet = QuestionSet::create(['user_id' => $other->id, 'title' => 'O', 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0]);
        $quiz = Quiz::create(['user_id' => $other->id, 'group_id' => (string) Str::uuid(), 'title' => 'Q', 'code' => 'XYZ789', 'kind' => 'exam', 'is_open' => true]);
        $answer = QuizSubmission::create(['quiz_id' => $quiz->id, 'question_set_id' => $otherSet->id, 'token' => (string) Str::uuid(), 'student_name' => 'Aysel', 'user_id' => $id]);

        $this->deleteAs($user, ['password' => 'secret-pass-1'])->assertOk();

        // Someone joined the organization during the grace period.
        $joiner = User::factory()->create();
        $org->members()->attach($joiner->id, ['org_role' => 'teacher', 'status' => Organization::MEMBER_ACTIVE]);

        $this->travel(13)->days();
        $this->artisan('accounts:purge')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $id]);

        $this->travel(2)->days();
        $this->artisan('accounts:purge')->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $id]);
        $this->assertDatabaseMissing('question_sets', ['id' => $set->id]);
        Storage::disk('local')->assertMissing("profiles/{$id}/avatar.jpg");
        Storage::disk('local')->assertMissing("documents/{$id}/notes.pdf");
        Storage::disk('local')->assertExists('profiles/999/keep.jpg');

        // The organization is now the joiner's, logo and all.
        $this->assertSame($joiner->id, $org->fresh()->owner_id);
        Storage::disk('local')->assertExists("orgs/{$org->id}/logo.png");

        // Kept, without the person: the payment record and the other teacher's gradebook.
        $this->assertDatabaseHas('purchases', ['user_id' => null, 'amount_azn' => 5]);
        $this->assertNull($answer->fresh()->user_id);

        Notification::assertSentOnDemand(AccountDeleted::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'mellim@example.com');
    }

    public function test_an_admin_delete_removes_the_files_too(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = $this->teacher();
        Storage::disk('local')->put("profiles/{$user->id}/cv.pdf", 'x');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$user->id}")->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        Storage::disk('local')->assertMissing("profiles/{$user->id}/cv.pdf");
        Notification::assertNotSentTo(new AnonymousNotifiable, AccountDeleted::class);
    }

    public function test_me_says_whether_the_account_has_a_password(): void
    {
        $this->actingAs($this->teacher(), 'sanctum')->getJson('/api/me')->assertJsonPath('has_password', true);
        $this->actingAs($this->teacher(['email' => 'g@example.com', 'password' => null, 'google_id' => 'g']), 'sanctum')
            ->getJson('/api/me')->assertJsonPath('has_password', false);
    }
}
