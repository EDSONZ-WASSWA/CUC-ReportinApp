<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * L252.2: the IT admin's test email to their own address, sent at once (not queued) so the answer
 * says whether the mailer took it. It holds no setting, host or secret.
 */
final class MailTestNotification extends Notification
{
    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) Settings::instance()->get('org.app_name', $notifiable->conference_id ?? null);
        $replace = ['app' => $app, 'name' => $notifiable->name];

        return (new MailMessage)
            ->subject(__('cuc.mail.mail_test.subject', $replace))
            ->greeting(__('cuc.mail.security.greeting', $replace))
            ->line(__('cuc.mail.mail_test.line', $replace))
            ->line(__('cuc.mail.mail_test.next', $replace));
    }
}
