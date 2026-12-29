<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An alert about the platform by email (L242.3): to the IT admins beside their in-app notice, and
 * to the system owners' addresses (OWNER_ALERT_EMAILS). It names what failed and its code, never a
 * report figure, a member's name or a secret.
 */
final class SystemAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string>  $replace
     * @param  string|null  $url  where the button leads (phase 10: the owner portal); the app's admin pages by default
     */
    public function __construct(public readonly string $type, public readonly array $replace = [], public readonly ?string $url = null)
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
        $settings = Settings::instance();
        $app = (string) $settings->get('org.app_name', $notifiable->conference_id ?? $settings->homeConferenceId());
        $replace = ['app' => $app, ...$this->replace];

        return (new MailMessage)
            ->subject(__("cuc.mail.{$this->type}.subject", $replace))
            ->line(__("cuc.mail.{$this->type}.line", $replace))
            ->line(__("cuc.mail.{$this->type}.next", $replace))
            ->action(__("cuc.mail.{$this->type}.action"), $this->url ?? rtrim((string) config('app.frontend_url'), '/').'/admin');
    }
}
