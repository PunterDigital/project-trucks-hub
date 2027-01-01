<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;

/**
 * Choosing a new password with a link that doesn't work gives one answer (#7428), whatever
 * the reason: the link is no longer valid.
 */
class NeutralPasswordResetResponse extends FailedPasswordResetResponse implements FailedPasswordResetResponseContract
{
    /**
     * Fortify passes the real status; it is ignored on purpose.
     */
    public function __construct()
    {
        parent::__construct(Password::INVALID_TOKEN);
    }
}
