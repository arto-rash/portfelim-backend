<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "You are founding teacher #N" — sent once, when a teacher claims a spot
 * (see App\Services\FoundingMembers). Queued, so publishing a profile never
 * waits on SMTP. Azerbaijani, like every mail the product sends.
 */
class FoundingMemberWelcome extends Notification implements ShouldQueue
{
    use Queueable;

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $no = $notifiable->founding_member_no;
        $slug = $notifiable->teacherProfile?->slug;

        $mail = (new MailMessage)
            ->subject("Təbriklər! Siz Jabish-in {$no} nömrəli təsisçi müəllimisiniz")
            ->greeting('Salam, '.$notifiable->name.'!')
            ->line('Müəllimlər Gününüz mübarək!')
            ->line("Jabish-də profil yaradan ilk 25 müəllimdən birisiniz — {$no} nömrəli təsisçi müəllimimiz siz oldunuz.")
            ->line('Hədiyyəniz: AI imtahan yaradıcısı, dərs materialları və AI ilə yoxlama sizin üçün ömürlük pulsuzdur.')
            ->action('Jabish-ə daxil olun', EmailVerificationController::appUrl().'/dashboard');

        if ($slug) {
            $mail->line('Profiliniz: '.config('founding.site_url').'/teacher/'.$slug);
        }

        return $mail->salutation('Jabish komandası');
    }
}
