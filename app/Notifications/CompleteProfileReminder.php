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

    /** @param  string|null  $call  how to address them when the account name won't do ("Namiq müəllim") */
    public function __construct(public int $spotsLeft, public ?string $call = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $name = $this->call ?? $notifiable->name;

        return (new MailMessage)
            ->subject("{$name}, profiliniz sizi gözləyir 🎁")
            ->greeting('Salam, '.$name.'! 👋')
            ->line('Jabish-də hesabınızı görürük, amma profiliniz hələ dərc olunmayıb — tamamlamağa cəmi bir neçə dəqiqə qalıb.')
            ->line("Xatırladırıq: profilini dərc edən ilk 25 müəllimə AI alətləri ömürlük pulsuzdur. Hazırda cəmi {$this->spotsLeft} yer qalıb.")
            ->line('Bu arada yeniliklərimiz də var ✨ İmtahanlarınıza qrafiklər, həndəsi fiqurlar, fizika çertyojları (qüvvələr, linzalar, elektrik dövrələri), diaqramlar, cədvəllər və şəkillər əlavə edə bilərsiniz — AI bunları özü də hazırlaya bilir.')
            ->action('Profilimi tamamla', EmailVerificationController::appUrl().'/onboarding')
            ->line('Fənlər, qiymət və əlaqə nömrəsi — bu qədər. Sualınız olsa, məmnuniyyətlə kömək edərik.')
            ->salutation('Hörmətlə, Jabish komandası');
    }
}
