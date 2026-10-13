<?php

namespace App\Notifications;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * For teachers whose hidden profile has no phone number: a profile can't be
 * opened without one. Lists what else is still missing, and the founding
 * offer while spots are left. Sent by `profiles:remind-phone`, never
 * automatically.
 */
class PhoneMissingReminder extends Notification implements ShouldQueue
{
    use Queueable;

    /** Form field (TeacherProfile::publishErrors keys) → what to call it. */
    public const MISSING = [
        'phone' => 'telefon nömrəsi',
        'is_public' => 'qısa məlumat (başlıq və ya haqqınızda)',
        'subjects' => 'fənn',
        'grades' => 'sinif',
        'rates' => 'dərs qiyməti',
        'city' => 'şəhər',
    ];

    /**
     * @param  list<string>  $missing  publishErrors() keys, the phone among them
     * @param  string|null  $call  how to address them when the account name won't do ("Namiq müəllim")
     */
    public function __construct(public array $missing, public int $spotsLeft, public ?string $call = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $name = $this->call ?? $notifiable->name;
        $left = array_values(array_intersect_key(self::MISSING, array_flip($this->missing)));

        $mail = (new MailMessage)
            ->subject("{$name}, profilinizi açmaq üçün telefon nömrəsi lazımdır")
            ->greeting('Salam, '.$name.'! 👋')
            ->line('Jabish-də profilinizi hazırlamağa başlamısınız, amma o hələ açılmayıb — telefon nömrəniz yoxdur. Şagirdlər və valideynlər sizinlə məhz bu nömrə ilə əlaqə saxlayır, ona görə nömrəsiz profil açıla bilmir.')
            ->line('Narahat olmayın: nömrəniz səhifədə açıq yazılmır — ziyarətçi onu yalnız "Əlaqəni göstər" düyməsinə toxunanda görür.')
            ->line($left === ['telefon nömrəsi']
                ? 'Yalnız telefon nömrəsi qalıb — bir dəqiqəlik işdir.'
                : 'Profilinizi açmaq üçün qalanlar: '.implode(', ', $left).'.');

        if ($this->spotsLeft > 0) {
            $mail->line("Xatırladırıq: profilini açan ilk 25 müəllimə AI alətləri ömürlük pulsuzdur — hazırda cəmi {$this->spotsLeft} yer qalıb.");
        }

        return $mail
            ->action('Profilimi tamamla', EmailVerificationController::appUrl().'/onboarding')
            ->line('Sualınız olsa, məmnuniyyətlə kömək edərik.')
            ->salutation('Hörmətlə, Jabish komandası');
    }
}
