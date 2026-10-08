<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** A note to the founders when someone asks to delete their account. */
class UserLeft extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId, public string $name, public string $email, public Carbon $purgeAt) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Hesab silinir: {$this->name}")
            ->greeting('Hesab silinməsi sorğusu')
            ->line("**Ad:** {$this->name}")
            ->line("**E-poçt:** {$this->email}")
            ->line('**Silinəcək:** '.$this->purgeAt->copy()->setTimezone('Asia/Baku')->format('d.m.Y').' (istifadəçi o vaxta qədər daxil olsa, ləğv olunur)')
            ->action('Admin paneldə bax', EmailVerificationController::appUrl().'/admin/users/'.$this->userId)
            ->salutation('Jabish');
    }
}
