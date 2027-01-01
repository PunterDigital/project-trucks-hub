<?php

namespace App\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-visitor limits on the public addresses that cost the most work (#7445): the preview
 * images, the sitemap, the driver and company search, event calendar files and invite pages.
 *
 * They're set far above what Discord, a search engine or a person needs. On the search pages a
 * signed-in driver has their own allowance, so a company sharing one connection doesn't share
 * one limit. The address is the visitor's own (config/trustedproxy.php), not Cloudflare's.
 */
final class PublicLimits
{
    /** Requests a minute, per limiter name. */
    public const PER_MINUTE = [
        'preview-image' => 120,
        'sitemap' => 30,
        'public-search' => 240,
        'event-calendar' => 60,
        'invite-page' => 30,
    ];

    public static function register(): void
    {
        foreach (self::PER_MINUTE as $name => $max) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($max)->by(self::key($name, $request)));
        }
    }

    private static function key(string $name, Request $request): string
    {
        // Only the search pages have a session; the others never look for a signed-in user.
        $user = $name === 'public-search' ? $request->user() : null;

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.ClientNetwork::of($request->ip());
    }
}
