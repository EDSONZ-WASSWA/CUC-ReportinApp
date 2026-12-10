<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    /** Register a push token. Web tokens carry the subscription endpoint + keys. */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['required', Rule::in(['ios', 'android', 'web'])],
            'endpoint' => ['nullable', 'string', 'max:4096'],
            'keys' => ['nullable', 'array'],
            'keys.p256dh' => ['nullable', 'string', 'max:512'],
            'keys.auth' => ['nullable', 'string', 'max:512'],
        ]);

        // For web the endpoint is the unique token; native uses the Expo token.
        $token = $input['platform'] === 'web' && ! empty($input['endpoint'])
            ? $input['endpoint']
            : $input['token'];

        $record = DeviceToken::withTrashed()->firstOrNew(['token_hash' => hash('sha256', $token)]);
        $record->fill([
            'conference_id' => $request->user()->conference_id,
            'user_id' => $request->user()->id,
            'platform' => $input['platform'],
            'token' => $token,
            'keys' => $input['keys'] ?? null,
            'last_seen_at' => now(),
        ]);
        $record->deleted_at = null;
        $record->save();

        return response()->json(['device' => ['id' => $record->id, 'platform' => $record->platform]], 201);
    }

    public function destroy(Request $request, DeviceToken $device): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 404);
        $device->delete();

        return response()->json(['ok' => true]);
    }

    /** What the client needs to decide whether to register for Web Push. */
    public function config(): JsonResponse
    {
        $enabled = extension_loaded('gmp')
            && (bool) config('push.vapid.public_key')
            && (bool) config('push.vapid.private_key');

        return response()->json([
            'web_push' => [
                'enabled' => $enabled,
                'vapid_public_key' => $enabled ? config('push.vapid.public_key') : null,
            ],
        ]);
    }
}
