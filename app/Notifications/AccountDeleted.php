<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The last mail: the account is gone. Sent to the address, after the purge. */
class AccountDeleted extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $name) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Jabish hesabınız silindi')
            ->greeting('Salam, '.$this->name.'!')
            ->line('Hesabınız və onunla bağlı məlumatlar birdəfəlik silindi.')
            ->line('Jabish-dən istifadə etdiyiniz üçün təşəkkür edirik. Nə vaxt istəsəniz, yenidən qeydiyyatdan keçə bilərsiniz.')
            ->salutation('Jabish komandası');
    }
}
