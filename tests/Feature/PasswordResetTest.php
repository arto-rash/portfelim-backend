<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** "Forgot password": the mailed link, the new password, and what it must not give away. */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_link_is_mailed_to_the_app_and_says_the_same_for_unknown_addresses(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'aynur@example.com']);

        $known = $this->postJson('/api/forgot-password', ['email' => 'aynur@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();
        $this->assertSame($known, $unknown);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
            $mail = $n->toMail($user);
            $this->assertStringContainsString('/reset-password?token='.$n->token.'&email=aynur%40example.com', $mail->actionUrl);
            $this->assertSame('Şifrəni yeniləyin – Jabish', $mail->subject);

            return true;
        });
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_a_new_password_logs_out_every_device_and_signs_in(): void
    {
        $user = User::factory()->create(['email' => 'aynur@example.com', 'email_verified_at' => null]);
        $user->createToken('phone');
        $user->createToken('laptop');
        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'aynur@example.com',
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('new-secret-1', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotNull($user->email_verified_at);

        $this->postJson('/api/login', ['email' => 'aynur@example.com', 'password' => 'new-secret-1'])->assertOk();

        // A link works once.
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'aynur@example.com',
            'password' => 'other-secret-2',
            'password_confirmation' => 'other-secret-2',
        ])->assertUnprocessable()->assertJsonValidationErrors('token');
    }

    public function test_a_wrong_token_or_address_is_refused_alike(): void
    {
        $user = User::factory()->create(['email' => 'aynur@example.com']);
        Password::createToken($user);
        $old = $user->password;

        foreach ([['aynur@example.com', 'not-the-token'], ['nobody@example.com', 'not-the-token']] as [$email, $token]) {
            $this->postJson('/api/reset-password', [
                'token' => $token,
                'email' => $email,
                'password' => 'new-secret-1',
                'password_confirmation' => 'new-secret-1',
            ])->assertUnprocessable()->assertJsonValidationErrors('token');
        }
        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_a_google_only_account_can_set_a_password(): void
    {
        $user = User::factory()->create(['email' => 'aynur@example.com', 'password' => null]);

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => 'aynur@example.com',
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ])->assertOk();

        $this->postJson('/api/login', ['email' => 'aynur@example.com', 'password' => 'new-secret-1'])->assertOk();
    }

    public function test_requests_for_one_address_are_limited(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'aynur@example.com']);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/forgot-password', ['email' => 'aynur@example.com'])->assertOk();
        }
        $this->withHeader('Accept-Language', 'az')
            ->postJson('/api/forgot-password', ['email' => 'Aynur@Example.com'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Çox tez-tez cəhd etdiniz.'));
    }
}
