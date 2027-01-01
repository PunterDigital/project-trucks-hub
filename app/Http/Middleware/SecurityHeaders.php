<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every response (#5533), the same set as the other Laravel apps.
 *
 * - HSTS for a year, no `preload` yet. Browsers ignore it over plain http, so it goes out on
 *   every response: Cloudflare sits in front of Forge, so `isSecure()` can't be trusted here.
 * - `frame-ancestors 'none'`: nothing frames the Hub (Forge's nginx adds X-Frame-Options
 *   SAMEORIGIN; CSP wins where both are set, so we don't send a second X-Frame-Options).
 *   `base-uri` and `object-src` are free. Styles aren't limited: Leaflet and Filament set
 *   them inline.
 * - The script policy (#7437), on pages only. It reports for now and blocks nothing: only
 *   scripts from our own site, and inline ones with this page's code (the nonce). The admin
 *   panel has its own policy, because Livewire and Alpine evaluate text as code there.
 *   Nothing collects the reports; the browser tests fail on them (`tests/e2e/fixtures.ts`).
 * - nosniff, Referrer-Policy and a Permissions-Policy that turns off what the Hub never uses
 *   (passkeys stay allowed: `publickey-credentials-*` isn't listed).
 */
class SecurityHeaders
{
    public const HEADERS = [
        'Strict-Transport-Security' => 'max-age=31536000',
        'Content-Security-Policy' => "frame-ancestors 'none'; base-uri 'self'; object-src 'none'",
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Vite, Livewire and Filament put it on their own script tags.
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if (self::isPage($response) && ! Vite::isRunningHot()) {
            $response->headers->set('Content-Security-Policy-Report-Only', self::scriptPolicy($request, $nonce));
        }

        // The Link header lists up to 20 files. `'self'` allows them already, and the code on each
        // one could make the headers too long for nginx's buffer.
        $links = $response->headers->all('Link');
        if ($links !== []) {
            $response->headers->set('Link', str_replace("; nonce=\"{$nonce}\"", '', $links));
        }

        return $response;
    }

    private static function scriptPolicy(Request $request, string $nonce): string
    {
        return $request->is('admin', 'admin/*')
            ? "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'"
            : "script-src 'self' 'nonce-{$nonce}'";
    }

    private static function isPage(Response $response): bool
    {
        return str_starts_with((string) $response->headers->get('Content-Type'), 'text/html');
    }
}
