<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;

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
    public function __construct(
        public readonly string $type,
        public readonly array $replace = [],
        public readonly ?string $url = null,
        public readonly bool $forItAdmins = false,
    ) {
        $this->afterCommit();
    }

    /**
     * L283.14: the alert as the IT admins get it when they are the last level: no owner portal link
     * (they cannot open the portal) and, where the text names a portal page, its `next_it_admin` text.
     */
    public function forItAdmins(): self
    {
        return new self($this->type, $this->replace, null, true);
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

        $next = $this->forItAdmins && Lang::has("cuc.mail.{$this->type}.next_it_admin") ? 'next_it_admin' : 'next';
        $action = $this->forItAdmins ? 'cuc.mail.it_admin_action' : "cuc.mail.{$this->type}.action";

        return (new MailMessage)
            ->subject(__("cuc.mail.{$this->type}.subject", $replace))
            ->line(__("cuc.mail.{$this->type}.line", $replace))
            ->line(__("cuc.mail.{$this->type}.{$next}", $replace))
            ->action(__($action), ($this->forItAdmins ? null : $this->url) ?? rtrim((string) config('app.frontend_url'), '/').'/admin');
    }
}
