<?php

namespace App\Services\Accounts;

use App\Exceptions\AppException;
use App\Models\AccountDeletionRequest;
use App\Models\Conference;
use App\Models\Department;
use App\Models\Posting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Postings\PostingService;
use App\Services\RevokedTokens;
use App\Services\TemporaryPasswordService;
use App\Support\Access;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The privileged accounts' actions (L241.1, L275): the officers, IT admins and system owners. One
 * service for `users:privileged` at the console (`$by` null) and the owner portal (`$by` the owner,
 * never the account itself). The same rules, audit actions and notices as the API; the caller
 * wraps it in `AuditLogger::within(['via' => …])`. A temporary password is returned once, never
 * logged.
 */
final class PrivilegedAccounts
{
    public function __construct(private readonly TemporaryPasswordService $passwords) {}

    /**
     * @param  array<string, mixed>  $values  role, name, email, phone
     * @param  list<string>  $roles  the roles that may be created here
     * @return array{user: User, password: string, role: string}
     */
    public function create(array $values, Conference $conference, ?User $by, string $via, array $roles = AccountControl::PRIVILEGED_ROLES): array
    {
        $input = Validator::make($values, [
            'role' => ['required', 'string', 'in:'.implode(',', $roles)],
            'name' => ['required', 'string', 'min:2', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
        ])->validate();
        $global = in_array($input['role'], Access::GLOBAL_ROLES, true);
        $conferenceId = $global ? null : $conference->id;
        $email = mb_strtolower($input['email']);
        if (User::query()->where('email', $email)->where('conference_id', $conferenceId)->exists()) {
            throw AppException::invalid('email_taken', 'email');
        }
        $temporary = TemporaryPasswordService::generate();

        $user = DB::transaction(function () use ($input, $conferenceId, $conference, $email, $temporary, $by, $via) {
            $user = User::create([
                'conference_id' => $conferenceId, 'name' => $input['name'], 'email' => $email,
                'phone' => $input['phone'] ?? null, ...TemporaryPasswordService::attributes($temporary),
                'status' => 'approved', 'decided_at' => now(),
            ]);
            RoleChanges::grant($user, $input['role'], $via);
            $posting = null;
            if (in_array($input['role'], Access::OFFICERS, true)) {
                $office = Department::query()->where('key', $input['role'])->value('id');
                if ($office) {
                    $posting = PostingService::open([
                        'conference_id' => $conference->id, 'user_id' => $user->id, 'post_type' => Posting::TYPE_UNIT,
                        'department_id' => (int) $office, 'position' => 'holder',
                    ], null, true, false);
                }
            }
            AuditLogger::record('user.create', $conferenceId ?? $conference->id, $by?->id, 'user', $user->id, ['role' => $input['role']]);
            $this->passwords->announce($user, null, 'create');
            // L283.3: a new officer account is listed for the officers and told to the other owners.
            AccountControl::changedByOwner($by, $user, 'created', $posting ? AccountControl::postingBrief($posting) : null);

            return $user;
        });

        return ['user' => $user, 'password' => $temporary, 'role' => $input['role']];
    }

    /** A temporary password (D76); every session ends. Returns the password, shown once. */
    public function resetPassword(User $user, ?User $by, int $auditConferenceId): string
    {
        self::assertNotSelf($user, $by);
        $temporary = TemporaryPasswordService::generate();
        DB::transaction(function () use ($user, $temporary, $by, $auditConferenceId) {
            $this->passwords->reset($user, $temporary, null);
            AuditLogger::record('user.reset_password', $user->conference_id ?? $auditConferenceId, $by?->id, 'user', $user->id);
            AccountControl::changedByOwner($by, $user, 'password_reset');
        });

        return $temporary;
    }

    /**
     * L265.6: a privileged account's new email address, audited by field name only (G14, L256.8);
     * then the email fallback is off for 72 hours and the old address is told (L238.7). Returns
     * false when the address is already the account's.
     */
    public function changeEmail(User $user, mixed $email, ?User $by, int $auditConferenceId): bool
    {
        self::assertNotSelf($user, $by);
        $email = mb_strtolower((string) Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:200']])->validate()['email']);
        $old = (string) $user->email;
        if ($email === mb_strtolower($old)) {
            return false;
        }
        if (User::query()->where('email', $email)->where('conference_id', $user->conference_id)->whereKeyNot($user->id)->exists()) {
            throw AppException::invalid('email_taken', 'email');
        }
        DB::transaction(function () use ($user, $email, $old, $by, $auditConferenceId) {
            $user->forceFill(['email' => $email])->save();
            AuditLogger::record('user.update', $user->conference_id ?? $auditConferenceId, $by?->id, 'user', $user->id, [
                'changed' => ['email'], 'before' => (object) [], 'after' => (object) [],
            ]);
            SecondStep::emailChangedByOther($user, $old, null);
            AccountControl::changedByOwner($by, $user, 'email_changed');
        });

        return true;
    }

    public function resetSecondStep(User $user, mixed $reason, ?User $by): void
    {
        self::assertNotSelf($user, $by);
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:500']])->validate()['reason'];
        if (! SecondStep::enabled($user)) {
            throw AppException::conflict('second_step_not_enabled');
        }
        SecondStep::resetByOther($user, $by, $reason);
        AccountControl::changedByOwner($by, $user, 'second_step_reset');
    }

    /** L246.4, with the API's rules; never the last system owner who can sign in. */
    public function suspend(User $user, mixed $until, mixed $reason, ?User $by): User
    {
        self::assertNotSelf($user, $by);
        if ($user->conference_id === null && $user->status === 'approved' && self::otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }

        return Suspensions::suspend($user, $until, $reason, $by);
    }

    public function unsuspend(User $user, ?User $by): User
    {
        self::assertNotSelf($user, $by);

        return Suspensions::unsuspend($user, $by);
    }

    public function deactivate(User $user, ?User $by, int $auditConferenceId): void
    {
        self::assertNotSelf($user, $by);
        if ($user->status === 'deactivated') {
            throw new AppException(409, 'invalid_status', ['status' => 'deactivated'], details: ['status' => 'deactivated']);
        }
        // Never the last system owner who can still sign in: no one could manage these accounts then.
        if ($user->conference_id === null && self::otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }
        DB::transaction(function () use ($user, $by, $auditConferenceId) {
            Suspensions::clearOnDeactivate($user);
            $user->forceFill(['status' => 'deactivated'])->save();
            RevokedTokens::revokeAll($user, 'deactivated');
            AuditLogger::record('user.deactivate', $user->conference_id ?? $auditConferenceId, $by?->id, 'user', $user->id);
        });
    }

    public function reactivate(User $user, ?User $by, int $auditConferenceId): void
    {
        self::assertNotSelf($user, $by);
        // G4: only a deactivated account comes back.
        if ($user->status !== 'deactivated') {
            throw new AppException(409, 'invalid_status', ['status' => (string) $user->status], details: ['status' => $user->status]);
        }
        DB::transaction(function () use ($user, $by, $auditConferenceId) {
            $user->update(['status' => 'approved']);
            AuditLogger::record('user.reactivate', $user->conference_id ?? $auditConferenceId, $by?->id, 'user', $user->id);
            AccountControl::changedByOwner($by, $user, 'reactivated');
        });
    }

    /** Opens an office posting (an officer's role, D27, D31). Any account of the conference may be posted. */
    public function post(User $user, Conference $conference, mixed $office, mixed $startsOn, ?User $by = null): Posting
    {
        self::assertNotSelf($user, $by);
        $input = Validator::make(['office' => $office, 'starts_on' => $startsOn], [
            'office' => ['required', 'string', 'in:'.implode(',', Access::OFFICERS)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
        ])->validate();
        if ($user->conference_id !== $conference->id) {
            throw AppException::notFound();
        }
        $officeId = Department::withoutGlobalScope('conference')->where('conference_id', $conference->id)
            ->where('key', $input['office'])->value('id') ?? throw AppException::notFound('office_not_found');

        return DB::transaction(function () use ($conference, $user, $officeId, $input, $by) {
            $posting = PostingService::open([
                'conference_id' => $conference->id, 'user_id' => $user->id, 'post_type' => Posting::TYPE_UNIT,
                'department_id' => (int) $officeId, 'position' => 'holder', 'starts_on' => $input['starts_on'] ?? null,
            ], null, true, false);
            AccountControl::changedByOwner($by, $user, 'posting_changed', AccountControl::postingBrief($posting));

            return $posting;
        });
    }

    public function endPosting(Posting $posting, mixed $endsOn, ?User $by, string $reason): Posting
    {
        $holder = User::query()->find($posting->user_id);
        if ($holder !== null) {
            self::assertNotSelf($holder, $by);
        }
        if (! AccountControl::isPrivilegedPosting($posting) && ! ($holder && AccountControl::isPrivileged($holder))) {
            throw AppException::forbidden('not_privileged');
        }
        $endsOn = Validator::make(['ends_on' => $endsOn], ['ends_on' => ['nullable', 'date_format:Y-m-d']])->validate()['ends_on'] ?? null;
        $readsContent = $holder !== null && AccountControl::readsContent($holder);

        return DB::transaction(function () use ($posting, $endsOn, $by, $reason, $holder, $readsContent) {
            $ended = PostingService::end($posting, $endsOn, $by, $reason, false, false);
            if ($holder !== null) {
                AccountControl::changedByOwner($by, $holder, 'posting_changed', AccountControl::postingBrief($ended), $readsContent);
            }

            return $ended;
        });
    }

    /**
     * L254.2: closes a privileged account's pending deletion request, as the IT admin closes the
     * others: postings ended, deactivated, anonymised, second step and devices cleared.
     */
    public function close(AccountDeletionRequest $request, ?User $by): User
    {
        $user = User::query()->find($request->user_id) ?? throw AppException::notFound();
        self::assertNotSelf($user, $by);
        if (! AccountControl::isPrivileged($user)) {
            throw AppException::forbidden('not_privileged');
        }
        if ($user->conference_id === null && $user->status === 'approved' && self::otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }
        AccountDeletions::close($request, null, null);

        return $user;
    }

    /** The approved system owners other than $user. */
    public static function otherActiveSystemOwners(User $user): int
    {
        return DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('model_has_roles.model_type', User::class)->where('roles.name', Access::SYSTEM_OWNER)
            ->where('users.id', '!=', $user->id)->where('users.status', 'approved')->whereNull('users.deleted_at')
            ->count();
    }

    /** Never one's own account (the console has no account: `$by` null). */
    private static function assertNotSelf(User $user, ?User $by): void
    {
        if ($by !== null && $by->id === $user->id) {
            throw AppException::invalid('self_action', 'user');
        }
    }
}
