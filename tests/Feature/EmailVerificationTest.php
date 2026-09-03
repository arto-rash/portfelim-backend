<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Email confirmation for password sign-ups. The Google side of the story —
 * accounts arriving already verified — is asserted in GoogleSignInTest, where
 * the real flow runs.
 */
class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_signup_sends_a_confirmation_mail_but_blocks_nothing(): void
    {
        Notification::fake();

        $this->postJson('/api/register', [
            'name' => 'Aynur Quliyeva',
            'email' => 'aynur@example.com',
            'role' => 'teacher',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonPath('user.email_verified_at', null);

        $user = User::where('email', 'aynur@example.com')->firstOrFail();
        Notification::assertSentTo($user, VerifyEmail::class);

        // Non-blocking: the fresh unverified account can use the API at once.
        $this->actingAs($user, 'sanctum')->getJson('/api/me')->assertOk();
    }

    public function test_the_mailed_link_verifies_and_redirects_into_the_app(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->get($url)->assertRedirectContains('/dashboard?verified=1');
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_tampered_link_is_refused(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        // Right signature, wrong hash (someone else's email): refused.
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1('other@example.com'),
        ]);
        // Refused means "not verified", not a JSON wall: the person lands on
        // the login page with an explanation.
        $this->get($url)->assertRedirectContains('/login?verify=invalid');

        // No signature at all: refused before the controller runs — and still
        // a human landing, not JSON.
        $this->get("/api/email/verify/{$user->id}/".sha1($user->email))
            ->assertRedirectContains('/login?verify=invalid');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_resend_sends_again_and_is_a_noop_once_verified(): void
    {
        Notification::fake();

        $unverified = User::factory()->create(['email_verified_at' => null]);
        $this->actingAs($unverified, 'sanctum')->postJson('/api/email/resend')->assertOk();
        Notification::assertSentTo($unverified, VerifyEmail::class);

        $verified = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($verified, 'sanctum')->postJson('/api/email/resend')->assertOk();
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_an_expired_link_redirects_to_login_instead_of_json(): void
    {
        $user = \App\Models\User::factory()->create(['email_verified_at' => null]);

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinute(), // already expired when clicked
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->get($url)
            ->assertRedirect()
            ->assertRedirectContains('/login?verify=invalid');
    }

}
