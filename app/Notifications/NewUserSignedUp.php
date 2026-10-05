<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A note to the founders for every new account (see User::booted). Sent to an
 * on-demand address, not to a user. The model is re-read when the job runs,
 * so what the mail reports is the account as sign-up finished it.
 */
class NewUserSignedUp extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public User $user)
    {
        $this->afterCommit();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $user = $this->user->loadMissing('referrer:id,name');
        $method = filled($user->google_id) ? 'Google' : 'e-poçt və şifrə';
        $total = User::count();

        $mail = (new MailMessage)
            ->subject("Yeni istifadəçi: {$user->name}")
            ->greeting('Yeni qeydiyyat')
            ->line("**Ad:** {$user->name}")
            ->line("**E-poçt:** {$user->email}")
            ->line('**Rol:** '.$user->role)
            ->line("**Giriş üsulu:** {$method}");

        if ($user->referrer) {
            $mail->line("**Dəvət edən:** {$user->referrer->name}");
        }

        return $mail
            ->line('**Vaxt:** '.$user->created_at->copy()->setTimezone('Asia/Baku')->format('d.m.Y H:i').' (Bakı)')
            ->line("Cəmi istifadəçi: {$total}")
            ->action('Admin paneldə bax', EmailVerificationController::appUrl().'/admin/users/'.$user->id)
            ->salutation('Jabish');
    }
}
