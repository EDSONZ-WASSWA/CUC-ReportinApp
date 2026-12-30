<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;

final class AuditLogger
{
    /** @var array<string, mixed> meta added to every entry written inside within() */
    private static array $context = [];

    /**
     * Runs $callback with $context added after the meta of every entry it writes; an entry's own
     * keys win (so `role.grant {via: posting}` keeps its `via`). Used by `users:privileged` for
     * `{via: "console", operator}` (L241.1).
     *
     * @param  array<string, mixed>  $context
     */
    public static function within(array $context, callable $callback): mixed
    {
        $previous = self::$context;
        self::$context = [...$previous, ...$context];
        try {
            return $callback();
        } finally {
            self::$context = $previous;
        }
    }

    /** A value of the context within() set for the entries being written (`via`, `operator`), or null. */
    public static function contextValue(string $key): mixed
    {
        return self::$context[$key] ?? null;
    }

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
            'meta' => self::$context === [] ? $meta : [...$meta, ...array_diff_key(self::$context, $meta)],
        ]);
    }
}
