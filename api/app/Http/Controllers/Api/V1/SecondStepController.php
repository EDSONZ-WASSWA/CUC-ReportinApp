<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Services\Auth\SecondStep;
use App\Services\Export\Qr\QrRenderer;
use App\Support\Security\Totp;
use App\Support\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The user's own second step (L238.4): its state, setting up or replacing an authenticator app,
 * new recovery codes, and turning it off when it is not required. Every answer that carries a
 * secret, the QR or recovery codes is `no-store`. The sign-in side (`POST /auth/second-step`) is
 * AuthController's.
 */
class SecondStepController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $fallback = SecondStep::emailFallback($user);
        $pending = SecondStep::pending($user);

        return response()->json([
            'required' => SecondStep::requiredFor($user),
            'enabled' => SecondStep::enabled($user),
            'method' => SecondStep::enabled($user) ? 'totp' : null,
            'confirmed_at' => $user->totp_confirmed_at?->toIso8601String(),
            'recovery_codes_left' => SecondStep::enabled($user) ? SecondStep::recoveryCodesLeft($user) : 0,
            'email_fallback' => ['available' => $fallback['available'], 'blocked_until' => $fallback['blocked_until']?->toIso8601String()],
            'pending' => $pending === null ? null : ['expires_at' => $pending['expires_at']->toIso8601String()],
        ]);
    }

    /** Starts an authenticator, or replaces one (then a current code is needed too). */
    public function startTotp(Request $request, QrRenderer $qr): JsonResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:64'],
        ]);
        $user = $request->user();
        SecondStep::assertPassword($user, $input['current_password']);
        if (SecondStep::enabled($user)) {
            // Someone who lost the phone and the codes goes through the IT admin's reset.
            if (blank($input['code'] ?? null) || ! SecondStep::checkTotpOrRecovery($user, (string) $input['code'])) {
                throw SecondStep::codeInvalid();
            }
        }
        $pending = SecondStep::startTotp($user);
        $issuer = (string) Settings::instance()->get('org.app_name', $user->conference_id);
        $uri = Totp::uri($issuer, (string) ($user->email ?: $user->phone ?: $user->name), $pending['secret']);

        return self::noStore(response()->json([
            'secret' => $pending['secret'],
            'otpauth_uri' => $uri,
            'qr_svg' => $qr->svg($uri),
            'expires_at' => $pending['expires_at']->toIso8601String(),
        ]));
    }

    public function confirmTotp(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $user = $request->user();
        $result = SecondStep::confirmTotp($user, $input['code'], $user->currentAccessToken()?->getKey());

        return self::noStore(response()->json([
            'recovery_codes' => $result['recovery_codes'],
            'confirmed_at' => $result['confirmed_at']->toIso8601String(),
        ]));
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:64'],
        ]);
        $user = $request->user();
        if (! SecondStep::enabled($user)) {
            throw AppException::conflict('second_step_not_enabled');
        }
        SecondStep::assertPassword($user, $input['current_password']);
        if (! SecondStep::checkTotp($user, $input['code'])) {
            throw SecondStep::codeInvalid();
        }

        return self::noStore(response()->json(['recovery_codes' => SecondStep::regenerateRecoveryCodes($user)]));
    }

    public function disable(Request $request): JsonResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:64'],
        ]);
        $user = $request->user();
        if (SecondStep::requiredFor($user)) {
            throw AppException::forbidden('second_step_required');
        }
        if (! SecondStep::enabled($user)) {
            throw AppException::conflict('second_step_not_enabled');
        }
        SecondStep::assertPassword($user, $input['current_password']);
        if (! SecondStep::checkTotpOrRecovery($user, $input['code'])) {
            throw SecondStep::codeInvalid();
        }
        SecondStep::disable($user);

        return response()->json(['ok' => true]);
    }

    /** No browser or proxy keeps an answer that carries a secret, a code or a token. */
    public static function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->remove('ETag');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
