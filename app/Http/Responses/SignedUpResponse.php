<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * After signing up: the one optional question (#8704). Its answer, or Skip, goes on to where the
 * driver was heading (an invite link, for example), else the dashboard.
 */
class SignedUpResponse implements RegisterResponse
{
    public function toResponse($request): Response
    {
        return $request->wantsJson() ? new JsonResponse('', 201) : to_route('signup-question.show');
    }
}
