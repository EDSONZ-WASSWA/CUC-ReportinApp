<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * L254.2: the person is told by email that their account was closed (sent to the address it had,
 * read before it was replaced) or that the request was refused, with the IT admin's note. Queued,
 * and sent only once the decision is saved. Never the reason they gave.
 */
final class AccountDeletionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $decision,
        public readonly string $name,
        public readonly ?int $conferenceId,
        public readonly ?string $note = null,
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
        $replace = ['app' => $app, 'name' => $this->name];

        $mail = (new MailMessage)
            ->subject(__("cuc.mail.account_deletion_{$this->decision}.subject", $replace))
            ->greeting(__('cuc.mail.security.greeting', $replace))
            ->line(__("cuc.mail.account_deletion_{$this->decision}.line", $replace));
        if (filled($this->note)) {
            $mail->line(__('cuc.mail.account_deletion_note', ['note' => $this->note]));
        }

        return $mail->line(__("cuc.mail.account_deletion_{$this->decision}.next", $replace));
    }
}
