<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A day after signing up, for a teacher whose profile is still hidden: what
 * is left, with a link straight to that step. Sent once per teacher by
 * `profiles:nudge-unfinished`.
 */
class UnfinishedProfileReminder extends Notification implements ShouldQueue
{
    use Queueable;

    /** stillMissing() key → what to call it. */
    public const MISSING = [
        'is_public' => 'qısa məlumat',
        'subjects' => 'fənn',
        'grades' => 'siniflər',
        'rates' => 'dərs qiyməti',
        'city' => 'şəhər',
        'phone' => 'telefon və ya WhatsApp nömrəsi',
    ];

    /** stillMissing() key → onboarding step (0-based, as in the wizard). */
    public const STEP = ['is_public' => 0, 'subjects' => 1, 'grades' => 1, 'city' => 3, 'rates' => 3, 'phone' => 4];

    /** @param  list<string>  $missing  TeacherProfile::stillMissing() keys */
    public function __construct(public array $missing, public int $spotsLeft) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $left = array_values(array_intersect_key(self::MISSING, array_flip($this->missing)));
        $steps = array_intersect_key(self::STEP, array_flip($this->missing));
        $step = $steps === [] ? 4 : min($steps);

        $mail = (new MailMessage)
            ->subject(count($left) === 1
                ? "{$notifiable->name}, profilinizi açmağa bir addım qalıb"
                : "{$notifiable->name}, profilinizi tamamlayın")
            ->greeting('Salam, '.$notifiable->name.'! 👋')
            ->line('Jabish-də qeydiyyatdan keçdiniz — xoş gəlmisiniz! Profiliniz hələ gizlidir, ona görə valideynlər və şagirdlər sizi müəllim siyahısında görmür.')
            ->line(count($left) === 1
                ? 'Yalnız '.$left[0].' qalıb — bir dəqiqəlik işdir.'
                : 'Profilinizi açmaq üçün qalanlar: '.implode(', ', $left).'.');

        if (in_array('phone', $this->missing, true)) {
            $mail->line('Nömrəniz profildə hamıya açıq yazılmır: onu yalnız sizinlə əlaqə saxlamaq istəyən valideyn düyməyə basanda görür.');
        }
        if ($this->spotsLeft > 0) {
            $mail->line("Profilini açan ilk 25 müəllimə AI alətləri ömürlük pulsuzdur — hazırda {$this->spotsLeft} yer qalıb.");
        }

        return $mail
            ->action('Profilimi tamamla', EmailVerificationController::appUrl().'/onboarding?step='.($step + 1))
            ->line('Sualınız olsa, bu məktuba cavab yazın — kömək edərik.')
            ->salutation('Hörmətlə, Jabish komandası');
    }
}
