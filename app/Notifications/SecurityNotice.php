<?php

namespace App\Notifications;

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
