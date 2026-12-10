<?php

namespace App\Services;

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
            self::dispatchPush($id, $type, $data);
        }
    }

    /** Push fan-out arrives in R4; the in-app row is the durable record. */
    private static function dispatchPush(int $userId, string $type, array $data): void
    {
    }
}
