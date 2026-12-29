<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Auth\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The user's own sessions (L239.3): every device signed in, and signing one or all others out.
 * Only the account's own tokens; another's id answers 404 as an unknown one.
 */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $this->currentId($request);

        return response()->json([
            'data' => Sessions::live($user)->map(fn (PersonalAccessToken $t) => Sessions::describe($t, $current))->values(),
        ]);
    }

    public function destroy(Request $request, string $session): JsonResponse
    {
        $user = $request->user();
        $token = ctype_digit($session) ? $user->tokens()->whereKey((int) $session)->first() : null;
        if ($token === null) {
            throw AppException::notFound();
        }
        $token->delete();
        AuditLogger::record('auth.session_revoked', $user->conference_id, $user->id, 'user', $user->id, ['session_id' => $token->id]);

        return response()->json(['ok' => true]);
    }

    public function signOutOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $others = $user->tokens();
        $current = $this->currentId($request);
        if ($current !== null) {
            $others->whereKeyNot($current);
        }
        $count = (int) $others->delete();
        AuditLogger::record('auth.sessions_revoked', $user->conference_id, $user->id, 'user', $user->id, ['count' => $count]);

        return response()->json(['revoked' => $count]);
    }

    private function currentId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }
}
