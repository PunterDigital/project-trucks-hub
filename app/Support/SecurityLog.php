<?php

namespace App\Support;

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Notifications\SecurityNotice;
use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Records sign-ins, failed sign-ins and account changes with the IP address (#7448), and tells
 * the driver about password and two-factor changes. It stores nothing that was typed: no password
 * and no email address, also not for an address without an account.
 *
 * What framework events cover is listened to here; the controllers record the rest.
 */
final class SecurityLog
{
    private static bool $muteSignIns = false;

    public static function record(SecurityEventType $type, ?Authenticatable $user): void
    {
        // A record that can't be written never stops someone from signing in.
        rescue(fn () => (new SecurityEvent)->forceFill([
            'user_id' => $user?->getAuthIdentifier(),
            'event' => $type,
            'ip_address' => request()->ip(),
        ])->save());
    }

    /**
     * Run something that logs the driver in again without being a sign-in, such as a fresh
     * "remember me" cookie after a password change.
     */
    public static function withoutSignIn(Closure $callback): void
    {
        self::$muteSignIns = true;

        try {
            $callback();
        } finally {
            self::$muteSignIns = false;
        }
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, function (Login $event): void {
            if (! self::$muteSignIns) {
                self::record(SecurityEventType::SignedIn, $event->user);
            }
        });
        $events->listen(Failed::class, function (Failed $event): void {
            // "Confirm your password" fires this too, for someone who is already signed in.
            if (! Auth::guard('web')->hasUser()) {
                self::record(SecurityEventType::SignInFailed, $event->user);
            }
        });
        $events->listen(TwoFactorAuthenticationFailed::class, fn (TwoFactorAuthenticationFailed $event) => self::record(SecurityEventType::TwoFactorFailed, $event->user));

        $events->listen(PasswordReset::class, fn (PasswordReset $event) => self::tell(SecurityEventType::PasswordReset, $event->user));

        $events->listen(TwoFactorAuthenticationConfirmed::class, fn (TwoFactorAuthenticationConfirmed $event) => self::tell(SecurityEventType::TwoFactorEnabled, $event->user));
        $events->listen(TwoFactorAuthenticationEnabled::class, function (TwoFactorAuthenticationEnabled $event): void {
            // Usually the first step of turning it on, which counts once it is confirmed. With it on
            // already, this replaced the authenticator app.
            if ($event->user->two_factor_confirmed_at !== null) {
                self::tell(SecurityEventType::TwoFactorChanged, $event->user);
            }
        });
        $events->listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $event): void {
            // Fires as well when a set-up that was never confirmed is dropped.
            if ($event->user->wasChanged('two_factor_confirmed_at')) {
                self::tell(SecurityEventType::TwoFactorDisabled, $event->user);
            }
        });
        $events->listen(RecoveryCodesGenerated::class, fn (RecoveryCodesGenerated $event) => self::tell(SecurityEventType::RecoveryCodesRenewed, $event->user));

        $events->listen(PasskeyRegistered::class, fn (PasskeyRegistered $event) => self::record(SecurityEventType::PasskeyAdded, $event->user));
        $events->listen(PasskeyDeleted::class, fn (PasskeyDeleted $event) => self::record(SecurityEventType::PasskeyRemoved, $event->user));
    }

    /** Record it and send the driver a notice. */
    public static function tell(SecurityEventType $type, ?Authenticatable $user): void
    {
        self::record($type, $user);

        if ($user instanceof User && ($notice = SecurityNotice::about($type)) !== null) {
            $user->notify($notice);
        }
    }
}
