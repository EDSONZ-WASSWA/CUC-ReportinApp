<?php

namespace App\Services;

use App\Models\OwnerAlertSent;
use App\Models\User;
use App\Notifications\SupportEscalationNotification;
use App\Notifications\SystemAlertNotification;
use App\Support\Access;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The system owners' alerts by email (L242.3, L253, L264.1): a failed backup and an escalated
 * support issue. They go to OWNER_ALERT_EMAILS; when that is empty, to the system owners' own
 * accounts (approved, with an email address); when there are none, to the IT admins the caller
 * names. An alert that reaches no one would look handled when it is not.
 * Phase 10 (L276.6): every alert sent is recorded in `owner_alerts_sent` (its kind, the level that
 * received it and the time, never the email), listed on the portal's Alerts page.
 */
final class OwnerAlerts
{
    public const CONFIGURED = 'owner_alert_emails';

    public const SYSTEM_OWNERS = 'system_owners';

    public const IT_ADMINS = 'it_admins';

    public const NONE = 'none';

    /** @return list<string> OWNER_ALERT_EMAILS, the valid addresses only */
    public static function configured(): array
    {
        $list = array_map('trim', explode(',', (string) config('backup.owner_alert_emails')));

        return array_values(array_filter($list, fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /** @return Collection<int, User> the approved system owners with an email address (the spatie team join sidesteps the request's team) */
    public static function systemOwners(): Collection
    {
        return User::query()
            ->where('users.status', 'approved')
            ->whereNotNull('users.email')->where('users.email', '!=', '')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('roles.name', Access::SYSTEM_OWNER)
                ->select('model_has_roles.model_id'))
            ->orderBy('users.id')
            ->get();
    }

    /**
     * Sends the alert to the first level that has someone.
     *
     * @param  Collection<int, User>|null  $itAdmins  the last level; null when the IT admins are told another way already
     * @param  list<int>  $exceptOwners  system owners left out of the second level (one who asked knows already); the
     *                                   OWNER_ALERT_EMAILS addresses are never filtered
     * @return string the level used: CONFIGURED, SYSTEM_OWNERS, IT_ADMINS or NONE
     */
    public static function send(BaseNotification $notification, ?Collection $itAdmins, array $exceptOwners = []): string
    {
        $level = self::deliver($notification, $itAdmins, $exceptOwners);
        self::record(self::kindOf($notification), $level);

        return $level;
    }

    /**
     * Phase 10 (L276.3, L276.4): sends the alert unless one of its kind went out in the last
     * $seconds. Returns the level used, or null when it was not sent.
     *
     * @param  Collection<int, User>|null  $itAdmins
     */
    public static function sendAtMostEvery(int $seconds, SystemAlertNotification $notification, ?Collection $itAdmins): ?string
    {
        $recent = OwnerAlertSent::query()->where('kind', $notification->type)
            ->where('sent_at', '>', CarbonImmutable::now()->subSeconds($seconds))->exists();

        return $recent ? null : self::send($notification, $itAdmins);
    }

    /** The kind an alert is recorded as. */
    public static function kindOf(BaseNotification $notification): string
    {
        return match (true) {
            $notification instanceof SystemAlertNotification => $notification->type,
            $notification instanceof SupportEscalationNotification => 'support_escalated',
            default => mb_substr(strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', class_basename($notification))), 0, 40),
        };
    }

    private static function deliver(BaseNotification $notification, ?Collection $itAdmins, array $exceptOwners): string
    {
        $configured = self::configured();
        if ($configured !== []) {
            Notification::route('mail', $configured)->notify($notification);

            return self::CONFIGURED;
        }
        $owners = self::systemOwners()->reject(fn (User $u) => in_array($u->id, $exceptOwners, true))->values();
        if ($owners->isNotEmpty()) {
            Notification::send($owners, $notification);

            return self::SYSTEM_OWNERS;
        }
        $admins = ($itAdmins ?? collect())->filter(fn (User $u) => filled($u->email))->values();
        if ($admins->isNotEmpty()) {
            // L283.14: no owner portal link for the IT admins.
            Notification::send($admins, $notification instanceof SystemAlertNotification ? $notification->forItAdmins() : $notification);

            return self::IT_ADMINS;
        }

        return self::NONE;
    }

    /** The record of an alert; never a reason for the alert itself to fail. */
    private static function record(string $kind, string $level): void
    {
        try {
            OwnerAlertSent::query()->create(['kind' => $kind, 'level' => $level, 'sent_at' => CarbonImmutable::now()]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
