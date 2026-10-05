<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\NewUserSignedUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The founders hear about every new account. */
class NewUserNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signup_mails_every_founder(): void
    {
        Notification::fake();
        config(['services.admin.signup_notify_emails' => ['one@example.com', 'two@example.com']]);
        User::factory()->create(['name' => 'Inviting Teacher', 'referral_code' => 'FRIEND01']);

        $this->postJson('/api/register', [
            'name' => 'New Teacher',
            'email' => 'new@example.com',
            'role' => 'teacher',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'ref' => 'FRIEND01',
        ])->assertCreated();

        $user = User::where('email', 'new@example.com')->sole();
        Notification::assertSentOnDemand(
            NewUserSignedUp::class,
            function (NewUserSignedUp $n, array $channels, AnonymousNotifiable $to) use ($user) {
                $n->user->refresh(); // as the queued job would read it
                $mail = $n->toMail($to);
                $text = implode(' ', $mail->introLines);

                return $to->routes['mail'] === ['one@example.com', 'two@example.com']
                    && $n->user->is($user)
                    && str_contains($mail->subject, 'New Teacher')
                    && str_contains($text, 'new@example.com')
                    && str_contains($text, 'e-poçt və şifrə')
                    && str_contains($text, 'Inviting Teacher')
                    && str_ends_with($mail->actionUrl, '/admin/users/'.$user->id);
            },
        );
    }

    public function test_an_empty_address_turns_the_notice_off(): void
    {
        Notification::fake();
        config(['services.admin.signup_notify_emails' => []]);

        User::factory()->create();

        Notification::assertNothingSent();
    }
}
