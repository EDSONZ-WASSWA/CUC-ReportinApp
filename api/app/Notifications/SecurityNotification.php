<?php

namespace App\Notifications;

use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email beside a security notice in the app (D46, L238, L239.4): a sign-in from a new device, or
 * a change to the account's second step. It names what happened and when, never a code or a
 * secret. Queued, and sent only once the change is saved.
 */
final class SecurityNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, string>  $replace  the in-app notification's values */
    public function __construct(public readonly string $type, public readonly array $replace = [])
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
        $app = (string) Settings::instance()->get('org.app_name', $notifiable->conference_id ?? null);
        $replace = ['app' => $app, 'name' => $notifiable->name, ...$this->replace];

        return (new MailMessage)
            ->subject(__("cuc.mail.{$this->type}.subject", $replace))
            ->greeting(__('cuc.mail.security.greeting', $replace))
            ->line(__("cuc.mail.{$this->type}.line", $replace))
            ->line(__('cuc.mail.security.not_you'))
            ->action(__('cuc.mail.security.action'), config('app.frontend_url').'/login');
    }
}
