<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Analytics\ClientResolver;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;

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
        $this->registerAnalyticsRateLimit();
        $this->trackLastSeen();

        // The confirmation mail, in Azerbaijani. The user's UI language lives
        // in their browser's localStorage, which the server cannot see at
        // send time — so the mail is written in the product's home language
        // rather than guessing. The link itself is Laravel's standard signed
        // verification URL; only the words changed.
        VerifyEmail::toMailUsing(function (object $notifiable, string $url) {
            return (new MailMessage)
                ->subject('E-poçt ünvanınızı təsdiqləyin – Jabish')
                ->greeting('Salam!')
                ->line('Jabish hesabınızı bu e-poçt ünvanı ilə yaratdınız. Ünvanın sizə aid olduğunu təsdiqləmək üçün düyməyə klikləyin.')
                ->action('E-poçtu təsdiqlə', $url)
                ->line('Hesabı siz yaratmamısınızsa, bu məktubu nəzərə almayın.')
                ->salutation('Jabish komandası');
        });
    }

    /**
     * Rate limit for the analytics beacon.
     *
     * Keyed by the resolved client IP rather than the connection's: every
     * hit is relayed by the Next.js sites, so on the wire they all share
     * Vercel's egress address and a per-connection bucket would throttle the
     * whole audience as one visitor. ClientResolver only believes the
     * forwarded address when the relay's secret matches, so a direct caller
     * cannot dodge the limit by inventing addresses. A wide global ceiling
     * bounds the total regardless.
     */
    private function registerAnalyticsRateLimit(): void
    {
        RateLimiter::for('analytics-collect', fn (Request $request) => [
            Limit::perMinute((int) config('analytics.rate_per_minute'))
                ->by('analytics:'.ClientResolver::resolve($request)['ip']),
            Limit::perMinute(5000)->by('analytics:all'),
        ]);
    }

    /**
     * Record when (and from where) each user was last active, for the admin
     * user page.
     *
     * Every API request authenticates with a Sanctum bearer token, so that
     * is the moment to note it. Written at most once every five minutes per
     * user (or sooner if the IP changes) so it is not a write per request,
     * and through the query builder so `updated_at` keeps meaning "profile
     * changed".
     */
    private function trackLastSeen(): void
    {
        Event::listen(TokenAuthenticated::class, function (TokenAuthenticated $event) {
            $user = $event->token->tokenable;
            // An admin's "log in as" session is not the user being active.
            if (! $user instanceof User || str_starts_with((string) $event->token->name, User::IMPERSONATION_TOKEN)) {
                return;
            }

            $request = request();
            $ip = $request->ip();

            if ($user->last_seen_at?->gt(now()->subMinutes(5)) && $user->last_ip === $ip) {
                return;
            }

            DB::table('users')->where('id', $user->id)->update([
                'last_seen_at' => now(),
                'last_ip' => $ip,
                'last_user_agent' => $request->userAgent(),
            ]);
        });
    }
}
