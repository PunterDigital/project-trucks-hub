<?php

namespace App\Http\Responses;

use Filament\Auth\Http\Responses\Contracts\LogoutResponse as FilamentLogoutResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse;

/**
 * After signing out, on the site or in the admin panel: the home page, which tells the browser to
 * forget the page data in its history (#7437). The session is already a new one here.
 */
class SignedOutResponse implements FilamentLogoutResponse, LogoutResponse
{
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        Inertia::clearHistory();

        return to_route('home');
    }
}
