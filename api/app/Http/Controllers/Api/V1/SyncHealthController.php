<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceSyncState;
use App\Models\User;
use App\Support\Observability\AppClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `POST /me/sync-health` (L270.6): the state of this session's offline queue, five values only
 * (counts, the oldest item's age, the last error code, the last success). Never what is queued.
 * One row per session, replaced each time; not audited.
 */
final class SyncHealthController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'queued' => ['required', 'integer', 'min:0', 'max:100000'],
            'oldest_queued_seconds' => ['present', 'nullable', 'integer', 'min:0', 'max:31536000'],
            'failed' => ['required', 'integer', 'min:0', 'max:100000'],
            'last_error_code' => ['present', 'nullable', 'string', 'regex:/^[a-z0-9_]{1,60}$/'],
            'last_success_at' => ['present', 'nullable', 'date', 'before_or_equal:'.CarbonImmutable::now()->addMinutes(5)->toIso8601String()],
        ]);
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);

        $now = CarbonImmutable::now();
        $version = AppClient::version($request);
        $values = [
            'conference_id' => $user->conference_id,
            'user_id' => $user->id,
            'client' => (string) ($token->getAttribute('client') ?: AppClient::client($request) ?: 'web'),
            'app_version' => $version['version'] ?? $token->getAttribute('app_version'),
            'app_build' => $version['version'] !== null ? $version['build'] : $token->getAttribute('app_build'),
            'queued' => (int) $data['queued'],
            'oldest_queued_at' => $data['oldest_queued_seconds'] === null ? null : $now->subSeconds((int) $data['oldest_queued_seconds']),
            'failed' => (int) $data['failed'],
            'last_error_code' => $data['last_error_code'],
            'last_success_at' => $data['last_success_at'] === null ? null : CarbonImmutable::parse($data['last_success_at']),
            'reported_at' => $now,
        ];
        $row = DeviceSyncState::withoutGlobalScope('conference')->firstOrNew(['token_id' => $token->id]);
        $row->forceFill($values)->save();

        return response()->json(['ok' => true]);
    }
}
