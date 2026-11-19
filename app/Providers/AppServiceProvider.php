<?php

namespace App\Providers;

use App\Http\Controllers\Api\EmailVerificationController;
use App\Models\User;
use App\Services\Analytics\ClientResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Psr\Http\Message\RequestInterface;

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
        $this->registerRateLimits();
        $this->trackLastSeen();
        $this->registerModelFallback();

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

        // "Forgot password", in the same voice. The link opens the app's
        // reset page, which posts the token back to /reset-password.
        ResetPassword::createUrlUsing(fn (User $user, string $token) => EmailVerificationController::appUrl()
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset()));
        ResetPassword::toMailUsing(function (object $notifiable, string $token) {
            $url = call_user_func(ResetPassword::$createUrlCallback, $notifiable, $token);

            return (new MailMessage)
                ->subject('Şifrəni yeniləyin – Jabish')
                ->greeting('Salam!')
                ->line('Jabish hesabınız üçün şifrəni yeniləmək istəyi aldıq. Yeni şifrə təyin etmək üçün düyməyə klikləyin.')
                ->action('Yeni şifrə təyin et', $url)
                ->line('Keçid 60 dəqiqə etibarlıdır. Yeni şifrədən sonra bütün cihazlardan çıxış ediləcək.')
                ->line('Bu istəyi siz göndərməmisinizsə, məktubu nəzərə almayın — şifrəniz dəyişməyəcək.')
                ->salutation('Jabish komandası');
        });
    }

    /**
     * Limits on what can be guessed or flooded without an account.
     *
     * Keyed by the client IP, which is real here: Caddy is the only proxy and
     * sets X-Forwarded-For itself (checked against users.last_ip in production).
     * A whole class shares one school IP, so the quiz limits are per quiz and
     * sized for a full room starting at once.
     */
    /**
     * Every OpenRouter call gets a second model to fall back on: when the one
     * asked for errors, is rate-limited or is down, OpenRouter asks
     * services.openrouter.fallback_model instead and bills only that answer.
     * One place rather than a line in each of the fifteen call sites.
     */
    private function registerModelFallback(): void
    {
        Http::globalRequestMiddleware(function (RequestInterface $request) {
            $fallback = (string) config('services.openrouter.fallback_model');
            $base = rtrim((string) config('services.openrouter.base_url'), '/');
            if ($fallback === '' || $base === '' || ! str_starts_with((string) $request->getUri(), $base.'/chat/completions')) {
                return $request;
            }

            $body = json_decode((string) $request->getBody(), true);
            if (! is_array($body) || empty($body['model']) || isset($body['models']) || $body['model'] === $fallback) {
                return $request;
            }

            $body['models'] = [$body['model'], $fallback];
            $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $request->withBody(Utils::streamFor($json))->withHeader('Content-Length', (string) strlen($json));
        });
    }

    private function registerRateLimits(): void
    {
        $email = fn (Request $request) => mb_strtolower(trim((string) $request->input('email')));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.$email($request).'|'.$request->ip()),
            Limit::perMinute(30)->by('login:'.$request->ip()),
        ]);
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(10)->by('register:'.$request->ip()));
        RateLimiter::for('google', fn (Request $request) => Limit::perMinute(20)->by('google:'.$request->ip()));
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinutes(15, 3)->by('forgot:'.$email($request)),
            Limit::perHour(10)->by('forgot:'.$request->ip()),
        ]);
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinutes(15, 10)->by('reset:'.$request->ip()));
        RateLimiter::for('quiz', fn (Request $request) => [
            Limit::perMinute(120)->by('quiz:'.$request->route('id').'|'.$request->ip()),
            Limit::perMinute(300)->by('quiz:'.$request->ip()),
        ]);
        // Signed-in requests, per account: far above a person, well below a
        // script. Not on public routes — pages rendered on Vercel reach those
        // from a few shared addresses.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(600)->by('api:'.($request->user()?->id ?: $request->ip())));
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
