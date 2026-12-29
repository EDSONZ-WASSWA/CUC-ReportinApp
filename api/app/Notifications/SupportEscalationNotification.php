<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * L253: a support issue escalated to the system owners (OWNER_ALERT_EMAILS). Only the title, the
 * category and a link: never the description, the resolution, the reporter or a report figure.
 * Queued, and sent only once the change is saved.
 */
final class SupportEscalationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $issueId,
        public readonly string $title,
        public readonly string $category,
        public readonly ?int $conferenceId,
    ) {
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
        $app = (string) $settings->get('org.app_name', $this->conferenceId ?? $settings->homeConferenceId());
        $replace = [
            'app' => $app,
            'title' => $this->title,
            'category' => __("cuc.support.category.{$this->category}"),
        ];

        return (new MailMessage)
            ->subject(__('cuc.mail.support_escalated.subject', $replace))
            ->line(__('cuc.mail.support_escalated.line', $replace))
            ->line(__('cuc.mail.support_escalated.category', $replace))
            ->action(__('cuc.mail.support_escalated.action'), rtrim((string) config('app.frontend_url'), '/').'/admin/support/'.$this->issueId);
    }
}
