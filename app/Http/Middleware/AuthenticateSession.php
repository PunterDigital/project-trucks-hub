<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession as BaseAuthenticateSession;
use Inertia\Inertia;

/**
 * Laravel's AuthenticateSession for the web group (#7433): a session whose password hash no longer
 * matches the account's is signed out. It leaves requests alone that a token signed in: Sanctum's
 * guard has no session or "remember me", and the base class would fail on it.
 */
class AuthenticateSession extends BaseAuthenticateSession
{
    public function handle($request, Closure $next)
    {
        /** @var Request $request */
        if (! $this->auth->guard() instanceof SessionGuard) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    protected function logout($request)
    {
        try {
            parent::logout($request);
        } finally {
            // The session was just emptied (#7437).
            Inertia::clearHistory();
        }
    }
}
