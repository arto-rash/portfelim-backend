<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * For teachers who signed up but never published: the founding offer and how
 * many spots are left. Sent by `founding:remind`, never automatically.
 */
class CompleteProfileReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $spotsLeft) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Müəllimlər Günü hədiyyəsi: AI alətləri ömürlük pulsuz')
            ->greeting('Salam, '.$notifiable->name.'!')
            ->line('Müəllimlər Gününüz mübarək!')
            ->line('Jabish-də profil yaradan ilk 25 müəllimə AI alətləri ömürlük pulsuzdur. Hesabınız artıq var — profilinizi tamamlamağınız kifayətdir.')
            ->line("Hazırda {$this->spotsLeft} yer qalıb.")
            ->action('Profilimi tamamla', EmailVerificationController::appUrl().'/onboarding')
            ->line('Bir neçə dəqiqə çəkir: fənlər, qiymət və əlaqə nömrəsi.')
            ->salutation('Jabish komandası');
    }
}
