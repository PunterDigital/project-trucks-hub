<?php

namespace App\Auth;

use App\Enums\SecurityEventType;
use App\Support\SecurityLog;
use Laravel\Passkeys\Actions\VerifyPasskey as BaseVerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Records a sign-in with a passkey that was refused (#7448): the package has no event for it. */
class VerifyPasskey extends BaseVerifyPasskey
{
    public function __invoke(
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        ?PasskeyUser $user = null
    ): Passkey {
        try {
            return parent::__invoke($credential, $options, $user);
        } catch (InvalidPasskeyException $e) {
            // With a user it's "confirm it's you", not a sign-in.
            if ($user === null) {
                SecurityLog::record(SecurityEventType::SignInFailed, $this->ownerOf($credential));
            }

            throw $e;
        }
    }

    private function ownerOf(PublicKeyCredential $credential): ?PasskeyUser
    {
        try {
            return $this->getPasskey($credential)->user;
        } catch (InvalidPasskeyException) {
            return null;
        }
    }
}
