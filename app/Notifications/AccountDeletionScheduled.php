<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * "Your account will be deleted on …" — the receipt for a deletion request,
 * and the way back if it was not the owner who asked. Plain data rather than
 * the model, sent to the address (AccountDeletion::mail).
 */
class AccountDeletionScheduled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $name, public Carbon $purgeAt) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->purgeAt->copy()->setTimezone('Asia/Baku')->format('d.m.Y');

        return (new MailMessage)
            ->subject('Jabish hesabınız silinəcək')
            ->greeting('Salam, '.$this->name.'!')
            ->line('Hesabınızın silinməsi üçün sorğu aldıq. Hesabınız bağlandı və bütün cihazlardan çıxış edildi.')
            ->line("**{$date}** tarixində hesabınız və bütün məlumatlarınız (imtahanlar, ev tapşırıqları, siniflər, materiallar, profil və fayllar) birdəfəlik silinəcək.")
            ->line('Fikrinizi dəyişsəniz, bu tarixə qədər sadəcə hesabınıza daxil olun — silinmə avtomatik ləğv olunacaq.')
            ->action('Hesaba daxil ol', EmailVerificationController::appUrl().'/login')
            ->line('Bu sorğunu siz göndərməmisinizsə, dərhal daxil olun və şifrənizi dəyişin.')
            ->salutation('Jabish komandası');
    }
}
