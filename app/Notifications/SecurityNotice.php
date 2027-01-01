<?php

namespace App\Notifications;

use App\Enums\SecurityEventType;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * How someone signs in to an account changed (#7430). Unlike `HubNotice`, the email can't be
 * switched off in Settings → Notifications, and it can go to a bare address (the old one after
 * an email change). It holds only strings. A driver also gets it under the bell, at once.
 */
class SecurityNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $type,
        public string $message,
        public string $advice,
        public string $url,
        public string $subject,
        public string $actionText,
    ) {}

    public static function steamLinked(): self
    {
        return new self(
            'steam_linked',
            __('A Steam account was linked to your account and can now sign in to it.'),
            __('If this wasn’t you, unlink it under Settings → Connections and change your password.'),
            route('connections.edit'),
            __('A Steam account was linked to your account'),
            __('See your connections'),
        );
    }

    public static function steamUnlinked(): self
    {
        return new self(
            'steam_unlinked',
            __('Your Steam account was unlinked and can no longer sign in to your account.'),
            __('If this wasn’t you, change your password and link Steam again under Settings → Connections.'),
            route('connections.edit'),
            __('Your Steam account was unlinked'),
            __('See your connections'),
        );
    }

    /** To the old address. It doesn't name the new one. */
    public static function emailChanged(User $user): self
    {
        return new self(
            'email_changed',
            __('The email address of the account “:username” was changed. This address no longer signs in to it.', ['username' => $user->username ?? $user->name]),
            __('If this wasn’t you, contact us: the privacy page says how.'),
            route('privacy'),
            __('The email address of your account was changed'),
            __('Open the privacy page'),
        );
    }

    /** The notice for a password or two-factor change (#7448), or null when it has none. */
    public static function about(SecurityEventType $type): ?self
    {
        $text = match ($type) {
            SecurityEventType::PasswordChanged => [__('The password of your account was changed.'), __('Your password was changed')],
            SecurityEventType::PasswordSet => [__('A password was set for your account and can now sign in to it.'), __('A password was set for your account')],
            SecurityEventType::PasswordReset => [__('The password of your account was reset with a link sent to your email address. Passkeys and linked apps were removed.'), __('Your password was reset')],
            SecurityEventType::TwoFactorEnabled => [__('Two-factor authentication was turned on for your account.'), __('Two-factor authentication was turned on')],
            SecurityEventType::TwoFactorChanged => [__('The authenticator app of your account was replaced.'), __('Your authenticator app was replaced')],
            SecurityEventType::TwoFactorDisabled => [__('Two-factor authentication was turned off for your account.'), __('Two-factor authentication was turned off')],
            SecurityEventType::RecoveryCodesRenewed => [__('New two-factor recovery codes were made for your account. The old ones no longer work.'), __('New two-factor recovery codes were made')],
            default => null,
        };

        return $text === null ? null : new self(
            $type->value,
            $text[0],
            __('If this wasn’t you, set a new password with “Forgot password” on the sign-in page, then check Settings → Security.'),
            route('security.edit'),
            $text[1],
            __('Open your security settings'),
        );
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User ? ['database', 'mail'] : ['mail'];
    }

    /** @return array<string, string> */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    /** @return array{type: string, message: string, url: string} */
    public function toArray(object $notifiable): array
    {
        return ['type' => $this->type, 'message' => $this->message, 'url' => $this->url];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->subject)
            ->line($this->message)
            ->line($this->advice)
            ->action($this->actionText, $this->url);
    }
}
