<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Notifications\MailTestNotification;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\System\Releases;
use App\Services\SystemHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * System status, release history and the mail test (L252, `settings.manage`, L256.19). No answer
 * holds a secret, a host name, a user name, a password or a path.
 */
class SystemAdminController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json(SystemHealth::report());
    }

    public function releases(): JsonResponse
    {
        return response()->json(['data' => Releases::history()]);
    }

    /**
     * L252.2: a test email to the caller's own address, sent at once. 3 an hour per account
     * (throttle `mail-test`); every try is audited `system.mail_test {ok}`. A failure names no
     * reason: the mailer's message may hold a host or a user name.
     */
    public function mailTest(Request $request): JsonResponse
    {
        $user = $request->user();
        if (blank($user->email)) {
            throw AppException::invalid('no_email', 'email');
        }
        try {
            Notification::sendNow($user, new MailTestNotification);
        } catch (Throwable) {
            AuditLogger::record('system.mail_test', $user->conference_id, $user->id, null, null, ['ok' => false]);
            throw new AppException(503, 'mail_failed');
        }
        AuditLogger::record('system.mail_test', $user->conference_id, $user->id, null, null, ['ok' => true]);

        return response()->json(['sent_to' => SecondStep::emailHint($user->email)], 202);
    }
}
