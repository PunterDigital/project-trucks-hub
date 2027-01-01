<?php

namespace App\Enums;

/** What the Hub records to protect accounts (#7448). The values are stored and in the data export. */
enum SecurityEventType: string
{
    case SignedIn = 'signed_in';
    case SignInFailed = 'sign_in_failed';
    case TwoFactorFailed = 'two_factor_failed';
    case PasswordChanged = 'password_changed';
    case PasswordSet = 'password_set';
    case PasswordReset = 'password_reset';
    case EmailChanged = 'email_changed';
    case TwoFactorEnabled = 'two_factor_enabled';
    case TwoFactorChanged = 'two_factor_changed';
    case TwoFactorDisabled = 'two_factor_disabled';
    case RecoveryCodesRenewed = 'recovery_codes_renewed';
    case PasskeyAdded = 'passkey_added';
    case PasskeyRemoved = 'passkey_removed';
    case SteamLinked = 'steam_linked';
    case SteamUnlinked = 'steam_unlinked';
    case AppLinked = 'app_linked';
    case AppUnlinked = 'app_unlinked';

    /** @return list<self> */
    public static function failures(): array
    {
        return [self::SignInFailed, self::TwoFactorFailed];
    }
}
