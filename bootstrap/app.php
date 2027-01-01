<?php

use App\Http\Middleware\AuthenticateSession;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordApiUsage;
use App\Http\Middleware\RefuseListInput;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SignOutSuspended;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\ThrottleAccountRequests;
use App\Http\Middleware\VisitorAddressFromCloudflare;
use App\Support\SignupLabel;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'ability' => CheckForAnyAbility::class,
        ]);

        // API usage counters (#4667) must wrap auth and throttling to count 401s and 429s.
        // Laravel sorts every middleware in its priority list ahead of the route group's
        // others, so it has to be in that list itself.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: RecordApiUsage::class);

        // Security headers (#5533) on every response: pages, API, media, feeds and errors.
        $middleware->prepend(SecurityHeaders::class);

        // Behind Cloudflare (#5703): its ranges are in config/trustedproxy.php. Only the
        // visitor's address and the scheme are trusted, never a forwarded host.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        // Before TrustProxies: the visitor's address comes from the header Cloudflare sets
        // itself (#8379).
        $middleware->prepend(VisitorAddressFromCloudflare::class);

        // Only APP_URL's own host is answered (#7428); any other is a 400. Off in tests and
        // when APP_ENV is `local`. A second domain needs its host here first.
        $middleware->trustHosts(subdomains: false);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // The same session, without sign-up labels in the stored page address (#8704).
        $middleware->web(replace: [BaseStartSession::class => StartSession::class], append: [
            // A new password signs every other browser out (#7433).
            AuthenticateSession::class,
            // Card 6362: before anything reads the account forms' fields.
            RefuseListInput::class,
            // Card 5532: per-IP limits on sign-up and "forgot password".
            ThrottleAccountRequests::class,
            SignOutSuspended::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // A form that comes back with an error keeps its label in the address, not in the session (#8704).
        $exceptions->dontFlash(SignupLabel::FIELD);
        // Sentry (#4653): reports only when SENTRY_LARAVEL_DSN is set (production).
        Integration::handles($exceptions);
    })->create();
