<?php

namespace App\Services;

use App\Models\AppNotification;

/**
 * Writes in-app notifications (the inbox that always works). Push delivery reads the same rows
 * later (phase R4); nothing is sent by SMS or email (build prompt section 3).
 */
final class Notifier
{
    /**
     * @param  iterable<int>  $userIds
     * @param  array<string, mixed>  $replace  values for the translated title/body
     * @param  array<string, mixed>  $data
     */
    public static function send(iterable $userIds, ?int $conferenceId, string $type, array $replace = [], array $data = []): void
    {
        foreach ($userIds as $userId) {
            AppNotification::query()->create([
                'conference_id' => $conferenceId,
                'user_id' => $userId,
                'type' => $type,
                'title' => __("cuc.notifications.{$type}.title", $replace),
                'body' => __("cuc.notifications.{$type}.body", $replace),
                'data' => $data,
            ]);
        }
    }
}
