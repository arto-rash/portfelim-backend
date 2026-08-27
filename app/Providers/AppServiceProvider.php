<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The confirmation mail, in Azerbaijani. The user's UI language lives
        // in their browser's localStorage, which the server cannot see at
        // send time — so the mail is written in the product's home language
        // rather than guessing. The link itself is Laravel's standard signed
        // verification URL; only the words changed.
        VerifyEmail::toMailUsing(function (object $notifiable, string $url) {
            return (new MailMessage)
                ->subject('E-poçt ünvanınızı təsdiqləyin — Jabish')
                ->greeting('Salam!')
                ->line('Jabish hesabınızı bu e-poçt ünvanı ilə yaratdınız. Ünvanın sizə aid olduğunu təsdiqləmək üçün düyməyə klikləyin.')
                ->action('E-poçtu təsdiqlə', $url)
                ->line('Hesabı siz yaratmamısınızsa, bu məktubu nəzərə almayın.')
                ->salutation('Jabish komandası');
        });
    }
}
