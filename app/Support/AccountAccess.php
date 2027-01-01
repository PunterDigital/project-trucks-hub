<?php

namespace App\Support;

use App\Models\DeviceAuthorization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Taking back access to an account when its password is replaced (#7433). Browser sessions end by
 * themselves: the `AuthenticateSession` middleware compares each one with the password.
 */
final class AccountAccess
{
    /** Unlink every ProjectTrucks app, and drop link codes that were approved but not used yet. */
    public static function unlinkApps(User $user): void
    {
        DeviceAuthorization::query()->where('user_id', $user->id)->delete();
        $user->tokens()->delete();
    }

    /**
     * After a password reset through the account's email. Passkeys and linked apps work without
     * the password, so they go. While the email was never confirmed, nobody has shown that the
     * Steam link and two-factor set-up belong to the person who reads that mailbox: they go too.
     */
    public static function afterReset(User $user): void
    {
        DB::transaction(function () use ($user): void {
            self::unlinkApps($user);
            $user->passkeys()->delete();

            if (! $user->hasVerifiedEmail()) {
                $user->forceFill([
                    'steam_id' => null,
                    'show_steam_profile' => false,
                    'two_factor_secret' => null,
                    'two_factor_recovery_codes' => null,
                    'two_factor_confirmed_at' => null,
                ])->save();
            }
        });
    }
}
