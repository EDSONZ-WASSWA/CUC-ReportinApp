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
                // G5 (L200): an announcement's notifications follow it (hide, unhide, delete, edit).
                'announcement_id' => $type === 'announcement' && is_int($data['announcement_id'] ?? null) ? $data['announcement_id'] : null,
                'title' => __("cuc.notifications.{$type}.title", $replace),
                'body' => __("cuc.notifications.{$type}.body", $replace),
                'data' => $data,
            ]);
        }
    }
}
