<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the OLD address when someone other than the user changes the account's email (L238.7,
 * G14): the sign-in email code stays off for 72 hours, and the holder can act if they did not ask
 * for it. It never names the new address.
 */
final class EmailChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $name, public readonly ?int $conferenceId)
    {
        $this->afterCommit();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) Settings::instance()->get('org.app_name', $this->conferenceId);

        return (new MailMessage)
            ->subject(__('cuc.mail.email_changed.subject', ['app' => $app]))
            ->greeting(__('cuc.mail.security.greeting', ['name' => $this->name]))
            ->line(__('cuc.mail.email_changed.line', ['app' => $app]))
            ->line(__('cuc.mail.email_changed.fallback_off'))
            ->line(__('cuc.mail.security.not_you'));
    }
}
