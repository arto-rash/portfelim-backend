<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GoogleIdToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Google sign-in.
 *
 * The verifier itself is swapped out here — its job is checking a signature
 * against Google's keys, which needs Google. What is worth testing is what the
 * endpoint does with the claims once they are trusted, and what it does when
 * they are not: the account-linking rules, and the ways in which this must
 * refuse.
 */
class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    /** Stand in for a verified token carrying these claims. */
    private function verifierReturns(?array $claims): void
    {
        $fake = new class($claims) extends GoogleIdToken
        {
            public function __construct(private ?array $claims) {}

            public function verify(string $credential): ?array
            {
                return $this->claims;
            }
        };

        $this->app->instance(GoogleIdToken::class, $fake);
    }

    private function claims(string $sub = 'google-123', string $email = 'new@example.com'): array
    {
        return ['sub' => $sub, 'email' => $email, 'name' => 'Ayan Quliyeva'];
    }

    public function test_first_sign_in_creates_an_account(): void
    {
        $this->verifierReturns($this->claims());

        $response = $this->postJson('/api/auth/google', ['credential' => 'x'])
            ->assertCreated()
            ->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonPath('user.name', 'Ayan Quliyeva');

        $this->assertNotEmpty($response->json('token'));

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('google-123', $user->google_id);
        $this->assertNull($user->password, 'a Google account has no password');
        $this->assertSame('teacher', $user->role);
        // Google only issues tokens for verified addresses, so the account
        // arrives confirmed — no verification mail, no banner.
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_the_response_says_whether_it_created_the_account(): void
    {
        // This flag is what routes someone into onboarding, so it has to be
        // true exactly once.
        $this->verifierReturns($this->claims());
        $this->postJson('/api/auth/google', ['credential' => 'x'])
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->postJson('/api/auth/google', ['credential' => 'x'])
            ->assertOk()
            ->assertJsonPath('created', false);
    }

    public function test_linking_to_an_existing_account_does_not_count_as_created(): void
    {
        User::factory()->create(['email' => 'teacher@example.com', 'password' => 'secret-password']);
        $this->verifierReturns($this->claims(email: 'teacher@example.com'));

        $this->postJson('/api/auth/google', ['credential' => 'x'])
            ->assertOk()
            ->assertJsonPath('created', false);
    }

    public function test_returning_user_is_matched_by_google_id_not_recreated(): void
    {
        $this->verifierReturns($this->claims());
        $this->postJson('/api/auth/google', ['credential' => 'x'])->assertCreated();

        // Same person, same Google account, but they have since changed the
        // address on it — matching on email would create a second account.
        $this->verifierReturns($this->claims(email: 'renamed@example.com'));
        $this->postJson('/api/auth/google', ['credential' => 'x'])->assertOk();

        $this->assertSame(1, User::count());
        $this->assertSame('new@example.com', User::first()->email);
    }

    public function test_google_links_to_an_existing_password_account(): void
    {
        $existing = User::factory()->create([
            'email' => 'teacher@example.com',
            'password' => 'secret-password',
        ]);

        $this->verifierReturns($this->claims(email: 'teacher@example.com'));

        $this->postJson('/api/auth/google', ['credential' => 'x'])
            ->assertOk()
            ->assertJsonPath('user.id', $existing->id);

        $existing->refresh();
        $this->assertSame('google-123', $existing->google_id);
        $this->assertSame(1, User::count(), 'must link, not duplicate');
        $this->assertNotNull($existing->password, 'the password still works too');
    }

    public function test_a_rejected_token_is_refused(): void
    {
        $this->verifierReturns(null);

        $this->postJson('/api/auth/google', ['credential' => 'forged'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertSame(0, User::count());
    }

    public function test_credential_is_required(): void
    {
        $this->postJson('/api/auth/google', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_password_login_cannot_be_used_on_a_google_only_account(): void
    {
        $this->verifierReturns($this->claims());
        $this->postJson('/api/auth/google', ['credential' => 'x'])->assertCreated();

        // No password was ever set, so nothing should get in — and the error
        // must be the ordinary one, not something that reveals the account
        // exists or how it signs in.
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'anything'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_referral_is_credited_on_google_signup(): void
    {
        $referrer = User::factory()->create(['role' => 'teacher', 'referral_code' => 'ABC123']);
        $before = $referrer->credits;

        $this->verifierReturns($this->claims());
        $this->postJson('/api/auth/google', ['credential' => 'x', 'ref' => 'ABC123'])->assertCreated();

        $this->assertSame($referrer->id, User::where('email', 'new@example.com')->first()->referred_by);
        $this->assertGreaterThan($before, $referrer->refresh()->credits);
    }

    public function test_the_issued_token_actually_works(): void
    {
        $this->verifierReturns($this->claims());
        $token = $this->postJson('/api/auth/google', ['credential' => 'x'])->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'new@example.com');
    }
}
