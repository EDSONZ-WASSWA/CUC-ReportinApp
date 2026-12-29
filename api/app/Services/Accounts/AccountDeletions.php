<?php

namespace App\Services\Accounts;

use App\Exceptions\AppException;
use App\Models\AccountDeletionRequest;
use App\Models\DeviceToken;
use App\Models\LoginChallenge;
use App\Models\Posting;
use App\Models\SignInDevice;
use App\Models\User;
use App\Notifications\AccountDeletionNotification;
use App\Notifications\SystemAlertNotification;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Auth\SignInLocks;
use App\Services\NotificationService;
use App\Services\OwnerAlerts;
use App\Services\PermissionHolders;
use App\Services\Postings\PostingService;
use App\Services\RevokedTokens;
use App\Support\ConferenceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * L254.2: a person asks to close their own account; the IT admin closes it (or a system owner at the
 * console, for a privileged account) or refuses with a note. Closing keeps the account row, so
 * reports, sign-offs and church records keep their link, but nothing that names the person: the
 * name becomes "Former user #id", the email a placeholder, the phone empty. The reason, the note and
 * the old personal values are never logged.
 */
final class AccountDeletions
{
    public static function request(User $user, #[\SensitiveParameter] string $password, string $reason): AccountDeletionRequest
    {
        SecondStep::assertPassword($user, $password, 'password');

        $request = DB::transaction(function () use ($user, $reason) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (self::pendingOf($user) !== null) {
                throw AppException::conflict('deletion_request_pending');
            }
            $request = AccountDeletionRequest::withoutGlobalScope('conference')->create([
                'conference_id' => $user->conference_id, 'user_id' => $user->id,
                'reason' => $reason, 'status' => AccountDeletionRequest::PENDING,
            ]);
            AuditLogger::record('account.deletion_requested', $user->conference_id, $user->id, 'account_deletion_request', $request->id,
                ['deletion_request_id' => $request->id]);

            return $request;
        });

        if (AccountControl::isPrivileged($user)) {
            // A privileged account is closed by a system owner (L241.1): they are emailed, the IT admins are not told.
            // OWNER_ALERT_EMAILS, else the system owners' own accounts but the one who asked (L264.1 without
            // its last level: the IT admins may not close such an account, so they are never its fallback).
            OwnerAlerts::send(new SystemAlertNotification('account_deletion_requested', ['name' => $user->name]), null, [(int) $user->id]);
        } elseif ($user->conference_id !== null) {
            $admins = array_values(array_diff(PermissionHolders::ids((int) $user->conference_id, 'users.manage'), [$user->id]));
            NotificationService::notify($admins, (int) $user->conference_id, 'account_deletion_requested',
                ['name' => $user->name], ['deletion_request_id' => $request->id]);
        }

        return $request;
    }

    public static function withdraw(User $user): AccountDeletionRequest
    {
        return DB::transaction(function () use ($user) {
            $request = self::pendingOf($user, lock: true) ?? throw AppException::conflict('not_pending');
            $request->forceFill(['status' => AccountDeletionRequest::WITHDRAWN, 'decided_at' => now()])->save();
            AuditLogger::record('account.deletion_withdrawn', $user->conference_id, $user->id, 'account_deletion_request', $request->id,
                ['deletion_request_id' => $request->id]);

            return $request;
        });
    }

    /**
     * Closes the account of a pending request. The person is emailed first, at the address about to
     * be replaced. $by is null at the console.
     */
    public static function close(AccountDeletionRequest $request, ?User $by, ?string $note): AccountDeletionRequest
    {
        $account = User::query()->findOrFail($request->user_id);
        if ($by !== null) {
            if ($by->id === $account->id) {
                throw AppException::invalid('self_action', 'deletion_request');
            }
            AccountControl::assertCanManage($by, $account);
        }
        $email = $account->email;
        $name = $account->name;

        $request = DB::transaction(function () use ($request, $account, $by, $note) {
            $request = self::locked($request);
            if ($request->status !== AccountDeletionRequest::PENDING) {
                throw AppException::conflict('not_pending');
            }
            $today = ConferenceClock::today($account->conference_id);
            // L265.6: the cascade's `posting.end` and `role.revoke` entries name who closed the account.
            Posting::withoutGlobalScope('conference')->where('user_id', $account->id)
                ->whereIn('status', ['active', 'pending'])
                ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
                ->get()
                ->each(fn (Posting $p) => PostingService::end($p, $today, $by, 'account_closed', false, authorise: false));

            Suspensions::clearOnDeactivate($account);
            $account->forceFill([
                'status' => 'deactivated',
                'name' => "Former user #{$account->id}",
                'email' => "former-user-{$account->id}@invalid",
                'phone' => null,
                ...SecondStep::clearedColumns(),
                'email_fallback_blocked_until' => null,
            ])->save();
            RevokedTokens::revokeAll($account, 'deactivated');
            LoginChallenge::query()->where('user_id', $account->id)->whereNull('used_at')->update(['used_at' => now()]);
            SignInDevice::query()->where('user_id', $account->id)->delete();
            DeviceToken::query()->where('user_id', $account->id)->delete();

            $request->forceFill([
                'status' => AccountDeletionRequest::CLOSED, 'decided_by' => $by?->id, 'decided_at' => now(), 'note' => $note,
            ])->save();
            AuditLogger::record('account.closed', $account->conference_id ?? $request->conference_id, $by?->id, 'user', $account->id,
                ['deletion_request_id' => $request->id]);

            return $request;
        });
        SignInLocks::clearFor($account);

        if (filled($email) && ! str_ends_with((string) $email, '@invalid')) {
            Notification::route('mail', $email)->notify(new AccountDeletionNotification(
                AccountDeletionRequest::CLOSED, (string) $name, $account->conference_id, $note,
            ));
        }

        return $request;
    }

    public static function refuse(AccountDeletionRequest $request, User $by, string $note): AccountDeletionRequest
    {
        $account = User::query()->findOrFail($request->user_id);
        if ($by->id === $account->id) {
            throw AppException::invalid('self_action', 'deletion_request');
        }
        $request = DB::transaction(function () use ($request, $by, $note, $account) {
            $request = self::locked($request);
            if ($request->status !== AccountDeletionRequest::PENDING) {
                throw AppException::conflict('not_pending');
            }
            $request->forceFill([
                'status' => AccountDeletionRequest::REFUSED, 'decided_by' => $by->id, 'decided_at' => now(), 'note' => $note,
            ])->save();
            AuditLogger::record('account.deletion_refused', $account->conference_id ?? $request->conference_id, $by->id,
                'account_deletion_request', $request->id, ['deletion_request_id' => $request->id]);

            return $request;
        });
        NotificationService::notify([$account], $account->conference_id, 'account_deletion_decided',
            ['decision' => AccountDeletionRequest::REFUSED, 'note' => $note], ['deletion_request_id' => $request->id]);
        if (filled($account->email)) {
            $account->notify(new AccountDeletionNotification(AccountDeletionRequest::REFUSED, (string) $account->name, $account->conference_id, $note));
        }

        return $request;
    }

    /** The account's pending request, if any. */
    public static function pendingOf(User $user, bool $lock = false): ?AccountDeletionRequest
    {
        return AccountDeletionRequest::withoutGlobalScope('conference')->where('user_id', $user->id)
            ->where('status', AccountDeletionRequest::PENDING)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /** @return array{id: int, status: string, requested_at: ?string, decided_at: ?string, note: ?string} */
    public static function mine(AccountDeletionRequest $r): array
    {
        return [
            'id' => $r->id, 'status' => $r->status, 'requested_at' => $r->created_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(), 'note' => $r->note,
        ];
    }

    /** @return array<string, mixed> the IT admin's row */
    public static function row(AccountDeletionRequest $r): array
    {
        $account = $r->user;

        return [
            'id' => $r->id,
            'status' => $r->status,
            // L263: the id beside the account, so a request is always named ("Former user #id").
            'account_id' => (int) $r->user_id,
            'account' => $account ? [
                'id' => $account->id, 'name' => $account->name,
                'roles' => $account->relationLoaded('roles') ? $account->roles->pluck('name')->values()->all() : [],
            ] : null,
            'reason' => $r->reason,
            'requested_at' => $r->created_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decided_by' => $r->decider ? ['id' => $r->decider->id, 'name' => $r->decider->name] : null,
            'note' => $r->note,
        ];
    }

    private static function locked(AccountDeletionRequest $request): AccountDeletionRequest
    {
        return AccountDeletionRequest::withoutGlobalScope('conference')->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }
}
