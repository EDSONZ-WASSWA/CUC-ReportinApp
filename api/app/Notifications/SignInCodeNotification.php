<?php

namespace App\Notifications;

use App\Support\ConferenceClock;
use App\Support\Settings\Settings;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The sign-in code sent by email, the second step's fallback (L238.1, L238.7). Sent at once, never
 * queued (L256.18): the queue drains only once a minute. The code is in the email only; it is never
 * logged, and only its HMAC is stored.
 */
final class SignInCodeNotification extends Notification
{
    public function __construct(#[\SensitiveParameter] public readonly string $code, public readonly CarbonInterface $expiresAt) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $conferenceId = $notifiable->conference_id ?? null;
        $timezone = ConferenceClock::timezone($conferenceId);
        $app = (string) Settings::instance()->get('org.app_name', $conferenceId);

        return (new MailMessage)
            ->subject(__('cuc.mail.sign_in_code.subject', ['app' => $app]))
            ->greeting(__('cuc.mail.security.greeting', ['name' => $notifiable->name]))
            ->line(__('cuc.mail.sign_in_code.code', ['code' => $this->code]))
            ->line(__('cuc.mail.sign_in_code.expires', [
                'expires' => $this->expiresAt->copy()->setTimezone($timezone)->format('H:i'), 'timezone' => $timezone,
            ]))
            ->line(__('cuc.mail.sign_in_code.not_you'));
    }
}
