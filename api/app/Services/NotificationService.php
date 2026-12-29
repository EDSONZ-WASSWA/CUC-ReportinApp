<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * One call site for "tell these users something": dedupes the recipients, writes the in-app
 * notification row per user, and (later) fans out to push. Title/body come from the translated
 * notification catalogue in the per-language cuc.php files.
 */
final class NotificationService
{
    /**
     * @param  iterable<User>|Collection<int, User>|iterable<int>  $users  User models or ids
     * @param  array<string, mixed>  $replace  values for the translated title/body
     * @param  array<string, mixed>  $data
     */
    public static function notify(iterable $users, ?int $conferenceId, string $type, array $replace = [], array $data = []): void
    {
        $ids = [];
        foreach ($users as $user) {
            $id = $user instanceof User ? $user->id : (int) $user;
            $ids[$id] = $id;
        }
        if ($ids === []) {
            return;
        }

        Notifier::send(array_values($ids), $conferenceId, $type, $replace, $data);

        foreach ($ids as $id) {
            self::dispatchPush($id, $type, $replace, $data);
        }
    }

    /**
     * Push fan-out (Expo + Web Push) goes through the database queue; the in-app row is the durable
     * record. Every push payload's `data` carries the notification `type` (as the in-app row's), so
     * the app tells the notifications apart (Lead, 2026-12-28, phase 9).
     */
    private static function dispatchPush(int $userId, string $type, array $replace, array $data): void
    {
        $title = __("cuc.notifications.{$type}.title", $replace);
        $body = __("cuc.notifications.{$type}.body", $replace);
        SendPushNotification::dispatch($userId, $title, $body, ['type' => $type] + $data);
    }
}
