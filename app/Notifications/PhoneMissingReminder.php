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
 * opened without one. Lists what else is still missing and links straight to
 * the phone step. Sent by `profiles:remind-phone`, never automatically.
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

        return (new MailMessage)
            ->subject("{$name}, profilinizi açmağa bir addım qalıb")
            ->greeting('Salam, '.$name.'! 👋')
            ->line('Jabish-də müəllim profilinizi yaratmısınız, amma o hələ açılmayıb, çünki telefon nömrəniz yoxdur. Şagirdlər və valideynlər sizinlə məhz bu nömrə ilə əlaqə saxlayır.')
            ->line('Narahat olmayın: nömrəniz səhifədə açıq yazılmır. Ziyarətçi onu yalnız "Əlaqəni göstər" düyməsinə toxunanda görür.')
            ->line($left === ['telefon nömrəsi']
                ? 'Yalnız nömrə qalıb, bir dəqiqəlik işdir.'
                : 'Profilinizi açmaq üçün qalanlar: '.implode(', ', $left).'.')
            ->line('Aşağıdakı düymə sizi birbaşa nömrə addımına aparır. Nömrəni yazın və "Profilimi aç" düyməsinə toxunun.')
            ->line('Xatırladırıq: müəllimlər üçün Jabish hələlik tamamilə pulsuzdur.')
            // Step 5 of the profile setup is the phone, and it ends with "Profilimi aç".
            ->action('Nömrəni əlavə et və profili aç', EmailVerificationController::appUrl().'/onboarding?step=5')
            ->line('Sualınız olsa, məmnuniyyətlə kömək edərik.')
            ->salutation('Hörmətlə, Jabish komandası');
    }
}
