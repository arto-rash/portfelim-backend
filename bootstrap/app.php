<?php

use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SetLocale;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Render sits behind a TLS-terminating proxy; trust it so HTTPS is detected.
        $middleware->trustProxies(at: '*');

        // Localize API responses based on the client's Accept-Language header.
        $middleware->appendToGroup('api', SetLocale::class);

        // Gate route groups by account role, e.g. `role:teacher`.
        $middleware->alias(['role' => EnsureRole::class]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // supervisord runs `schedule:work` in the API container
        // (docker/supervisord.conf). Times are Baku wall-clock: the app
        // zone is UTC, where 04:00 would be 08:00 for the people using it.
        // 03:30–04:15 Baku is the quiet hour for both sites.
        // Accounts whose deletion grace period has run out (AccountDeletion).
        $schedule->command('accounts:purge')
            ->dailyAt('04:00')
            ->timezone(config('app.local_timezone'))
            ->withoutOverlapping();
        // Photo-check page photos after PhotoChecks::KEEP_DAYS.
        $schedule->command('photo:prune')
            ->dailyAt('04:15')
            ->timezone(config('app.local_timezone'))
            ->withoutOverlapping();
        // New teachers whose profile is still hidden a day after signing up.
        $schedule->command('profiles:nudge-unfinished')
            ->dailyAt('11:00')
            ->timezone(config('app.local_timezone'))
            ->withoutOverlapping();
        $schedule->command('analytics:prune')
            ->dailyAt('03:30')
            ->timezone(config('analytics.timezone'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // A rate limit hit, said in the person's language and with the wait.
        // The limiter runs before SetLocale, so the language is read here.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                app()->setLocale(SetLocale::localeFor($request));
                $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 60);

                return response()->json(
                    ['message' => trans('auth.too_many', ['seconds' => $seconds]), 'retry_after' => $seconds],
                    429,
                    $e->getHeaders(),
                );
            }
        });

        // The email-confirmation link is browser navigation, not an API call:
        // when its signature is stale or tampered the person must land on a
        // page, not a JSON 403. The login screen explains and, once they sign
        // in, the unverified banner offers a fresh link.
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            if ($request->is('api/email/verify/*')) {
                return redirect()->to(
                    EmailVerificationController::appUrl().'/login?verify=invalid',
                );
            }
        });
    })->create();
