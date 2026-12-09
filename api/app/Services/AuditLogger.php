<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;

final class AuditLogger
{
    /** @param array<string, mixed> $meta */
    public static function record(string $action, ?int $conferenceId, ?int $userId, ?string $subjectType = null, int|string|null $subjectId = null, array $meta = [], ?Request $request = null): void
    {
        $request ??= request();
        AuditLog::query()->create([
            'conference_id' => $conferenceId,
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId === null ? null : (string) $subjectId,
            'ip' => $request?->ip(),
            'user_agent' => mb_substr((string) $request?->userAgent(), 0, 500) ?: null,
            'meta' => $meta,
        ]);
    }
}
