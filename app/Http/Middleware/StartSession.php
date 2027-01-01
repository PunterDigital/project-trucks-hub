<?php

namespace App\Http\Middleware;

use App\Support\SignupLabel;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;

/**
 * Laravel keeps the last page's address in the session, for "back". A sign-up label in that
 * address isn't kept there (#8704).
 */
class StartSession extends BaseStartSession
{
    protected function storeCurrentUrl(Request $request, $session)
    {
        parent::storeCurrentUrl($request, $session);

        if ($request->query->has(SignupLabel::FIELD) && $session->previousUrl() === $request->fullUrl()) {
            $session->setPreviousUrl($request->fullUrlWithoutQuery([SignupLabel::FIELD]));
        }
    }
}
