<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ClientNetwork;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits on the account forms that send a mail or look an email address up
 * (#5532, #7428): sign-up (also through Steam), "forgot password", choosing a
 * new password with its link, and changing the address. Per network, and per
 * driver where there is one (config auth.account_limits). Going over shows
 * the form's email error instead of a bare 429 page.
 */
class ThrottleAccountRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->limitFor($request);

        if ($limit === null) {
            return $next($request);
        }

        [$key, $max, $decaySeconds] = $limit;

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

            throw ValidationException::withMessages([
                'email' => trans_choice(
                    'Too many attempts. Please try again in :count minute.|Too many attempts. Please try again in :count minutes.',
                    $minutes,
                ),
            ]);
        }

        RateLimiter::hit($key, $decaySeconds);

        return $next($request);
    }

    /**
     * @return array{0: string, 1: int, 2: int}|null
     */
    private function limitFor(Request $request): ?array
    {
        $network = ClientNetwork::of($request->ip());

        return match ($request->route()?->getName()) {
            'register.store' => ['account-register|'.$network, (int) config('auth.account_limits.register_per_hour'), 3600],
            'password.email' => ['account-password-reset|'.$network, (int) config('auth.account_limits.password_resets_per_minute'), 60],
            'password.update' => ['account-new-password|'.$network, (int) config('auth.account_limits.new_passwords_per_minute'), 60],
            'steam.store' => ['account-steam-sign-up|'.$network, (int) config('auth.account_limits.steam_sign_ups_per_minute'), 60],
            'profile.update' => $this->changesEmail($request)
                ? ['account-email-change|'.$request->user()?->getAuthIdentifier(), (int) config('auth.account_limits.email_changes_per_hour'), 3600]
                : null,
            default => null,
        };
    }

    private function changesEmail(Request $request): bool
    {
        $user = $request->user();
        $email = $request->input('email');

        return $user instanceof User && is_string($email) && Str::lower(trim($email)) !== Str::lower($user->email);
    }
}
