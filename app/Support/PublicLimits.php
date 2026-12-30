<?php

namespace App\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-visitor limits on the public addresses that cost the most work (#7445): the preview
 * images, the sitemap, the driver and company search, and event calendar files.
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

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.self::network((string) $request->ip());
    }

    /**
     * The address a limit counts on. An IPv6 connection is given a whole /64 block to pick
     * addresses from, so the block counts as one visitor; an IPv4 address counts as itself.
     */
    public static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        return bin2hex(substr((string) inet_pton($ip), 0, 8)).'/64';
    }
}
