<?php

namespace App\Console\Commands;

use App\Exceptions\AppException;
use App\Models\AccountDeletionRequest;
use App\Models\Conference;
use App\Models\Department;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\AccountDeletions;
use App\Services\Accounts\RoleChanges;
use App\Services\Accounts\Suspensions;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Postings\PostingService;
use App\Services\RevokedTokens;
use App\Services\TemporaryPasswordService;
use App\Support\Access;
use App\Support\CurrentConference;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * L241.1: until the owner portal exists (phase 10), system owners manage the privileged accounts
 * (the three officers, IT admins and system owners) here. The same rules, audit actions and notices
 * as the API, with `user_id` null and `{via: "console", operator}` on every entry. A temporary
 * password is printed once and never logged. `close` closes a privileged account's deletion request
 * (L254.2), as the IT admin closes the others.
 */
class ManagePrivilegedUsers extends Command
{
    public const ACTIONS = ['create', 'reset-password', 'reset-second-step', 'suspend', 'unsuspend', 'deactivate', 'reactivate', 'post', 'end-posting', 'close', 'email'];

    protected $signature = 'users:privileged
        {action : create, reset-password, reset-second-step, suspend, unsuspend, deactivate, reactivate, post, end-posting, close or email}
        {target? : the account (its id or email); for end-posting, the posting id; for close, the deletion request id}
        {--by= : your name, as the system owner running this (recorded in the audit log)}
        {--conference= : the conference slug}
        {--role= : create: president, executive_secretary, executive_treasurer, it_admin or system_owner}
        {--name= : create: the full name}
        {--email= : create: the email address}
        {--phone= : create: the phone number}
        {--office= : post: president, executive_secretary or executive_treasurer}
        {--starts-on= : post: the first day, YYYY-MM-DD (default today)}
        {--ends-on= : end-posting: the last day, YYYY-MM-DD (default today)}
        {--until= : suspend: the last day of the suspension, YYYY-MM-DD (after today, at most 366 days ahead)}
        {--reason= : reset-second-step: why (5 to 500 characters); suspend: why (3 to 500 characters)}
        {--to= : email: the new email address}';

    protected $description = 'Manage the officers\', IT admins\' and system owners\' accounts (system owners only, audited)';

    private Conference $conference;

    public function handle(TemporaryPasswordService $passwords): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, self::ACTIONS, true)) {
            $this->error('Unknown action. Use one of: '.implode(', ', self::ACTIONS).'.');

            return self::FAILURE;
        }
        $by = trim((string) $this->option('by'));
        if (mb_strlen($by) < 2 || mb_strlen($by) > 120) {
            $this->error('Give your name with --by="<name>" (2 to 120 characters); it is recorded in the audit log.');

            return self::FAILURE;
        }
        $conference = Conference::query()->where('slug', (string) $this->option('conference'))->first();
        if ($conference === null) {
            $this->error('Give the conference with --conference=<slug>.');

            return self::FAILURE;
        }
        $this->conference = $conference;

        try {
            return app(CurrentConference::class)->within($conference->id, fn () => AuditLogger::within(
                ['via' => 'console', 'operator' => $by],
                fn () => match ($action) {
                    'create' => $this->create($passwords),
                    'reset-password' => $this->resetPassword($passwords),
                    'reset-second-step' => $this->resetSecondStep(),
                    'suspend' => $this->suspend(),
                    'unsuspend' => $this->unsuspend(),
                    'deactivate' => $this->deactivate(),
                    'reactivate' => $this->reactivate(),
                    'post' => $this->post(),
                    'end-posting' => $this->endPosting(),
                    'close' => $this->close(),
                    'email' => $this->email(),
                },
            ));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        } catch (AppException $e) {
            $this->error($e->errorCode.': '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function create(TemporaryPasswordService $passwords): int
    {
        $input = Validator::make([
            'role' => $this->option('role'), 'name' => $this->option('name'),
            'email' => $this->option('email'), 'phone' => $this->option('phone'),
        ], [
            'role' => ['required', 'string', 'in:'.implode(',', AccountControl::PRIVILEGED_ROLES)],
            'name' => ['required', 'string', 'min:2', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
        ])->validate();
        $global = in_array($input['role'], Access::GLOBAL_ROLES, true);
        $conferenceId = $global ? null : $this->conference->id;
        $email = mb_strtolower($input['email']);
        if (User::query()->where('email', $email)->where('conference_id', $conferenceId)->exists()) {
            throw AppException::invalid('email_taken', 'email');
        }
        $temporary = TemporaryPasswordService::generate();

        $user = DB::transaction(function () use ($input, $conferenceId, $email, $temporary, $passwords) {
            $user = User::create([
                'conference_id' => $conferenceId, 'name' => $input['name'], 'email' => $email,
                'phone' => $input['phone'] ?? null, ...TemporaryPasswordService::attributes($temporary),
                'status' => 'approved', 'decided_at' => now(),
            ]);
            RoleChanges::grant($user, $input['role'], 'console');
            if (in_array($input['role'], Access::OFFICERS, true)) {
                $office = Department::query()->where('key', $input['role'])->value('id');
                if ($office) {
                    PostingService::open([
                        'conference_id' => $this->conference->id, 'user_id' => $user->id, 'post_type' => Posting::TYPE_UNIT,
                        'department_id' => (int) $office, 'position' => 'holder',
                    ], null, true, false);
                }
            }
            AuditLogger::record('user.create', $conferenceId ?? $this->conference->id, null, 'user', $user->id, ['role' => $input['role']]);
            $passwords->announce($user, null, 'create');

            return $user;
        });

        $this->info("Account {$user->id} made for {$user->name} ({$input['role']}).");
        $this->printPassword($temporary, $user);

        return self::SUCCESS;
    }

    private function resetPassword(TemporaryPasswordService $passwords): int
    {
        $user = $this->privilegedTarget();
        $temporary = TemporaryPasswordService::generate();
        DB::transaction(function () use ($user, $temporary, $passwords) {
            $passwords->reset($user, $temporary, null);
            AuditLogger::record('user.reset_password', $user->conference_id ?? $this->conference->id, null, 'user', $user->id);
        });
        $this->info("A temporary password was set on account {$user->id}; every device was signed out.");
        $this->printPassword($temporary, $user->fresh());

        return self::SUCCESS;
    }

    /**
     * L265.6: a privileged account's new email address, as `PUT /admin/users/{id}` changes the
     * others': audited by field name only (G14, L256.8); then the email fallback is off for 72
     * hours and the old address is told (L238.7).
     */
    private function email(): int
    {
        $user = $this->privilegedTarget();
        $email = mb_strtolower((string) Validator::make(['to' => $this->option('to')], [
            'to' => ['required', 'email', 'max:200'],
        ])->validate()['to']);
        $old = (string) $user->email;
        if ($email === mb_strtolower($old)) {
            $this->info("Account {$user->id} already has that address; nothing changed.");

            return self::SUCCESS;
        }
        if (User::query()->where('email', $email)->where('conference_id', $user->conference_id)->whereKeyNot($user->id)->exists()) {
            throw AppException::invalid('email_taken', 'email');
        }
        DB::transaction(function () use ($user, $email, $old) {
            $user->forceFill(['email' => $email])->save();
            AuditLogger::record('user.update', $user->conference_id ?? $this->conference->id, null, 'user', $user->id, [
                'changed' => ['email'], 'before' => (object) [], 'after' => (object) [],
            ]);
            SecondStep::emailChangedByOther($user, $old, null);
        });
        $this->info("The email address of account {$user->id} was changed. The old address was told, and the email code is off for 72 hours.");

        return self::SUCCESS;
    }

    private function resetSecondStep(): int
    {
        $user = $this->privilegedTarget();
        $reason = Validator::make(['reason' => $this->option('reason')], [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate()['reason'];
        if (! SecondStep::enabled($user)) {
            throw AppException::conflict('second_step_not_enabled');
        }
        SecondStep::resetByOther($user, null, $reason);
        $this->info("The second step of account {$user->id} was reset; every device was signed out. The holder sets it up again at the next sign-in.");

        return self::SUCCESS;
    }

    /** L246.4, with the API's rules; never the last system owner who can sign in. */
    private function suspend(): int
    {
        $user = $this->privilegedTarget();
        if ($user->conference_id === null && $user->status === 'approved' && $this->otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }
        $user = Suspensions::suspend($user, $this->option('until'), $this->option('reason'), null);
        $this->info("Account {$user->id} is suspended until the end of {$user->suspended_until?->toDateString()} and was signed out everywhere.");

        return self::SUCCESS;
    }

    private function unsuspend(): int
    {
        $user = Suspensions::unsuspend($this->privilegedTarget(), null);
        $this->info("Account {$user->id} is no longer suspended.");

        return self::SUCCESS;
    }

    private function deactivate(): int
    {
        $user = $this->privilegedTarget();
        if ($user->status === 'deactivated') {
            throw new AppException(409, 'invalid_status', ['status' => 'deactivated'], details: ['status' => 'deactivated']);
        }
        // Never the last system owner who can still sign in: no one could manage these accounts then.
        if ($user->conference_id === null && $this->otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }
        DB::transaction(function () use ($user) {
            Suspensions::clearOnDeactivate($user);
            $user->forceFill(['status' => 'deactivated'])->save();
            RevokedTokens::revokeAll($user, 'deactivated');
            AuditLogger::record('user.deactivate', $user->conference_id ?? $this->conference->id, null, 'user', $user->id);
        });
        $this->info("Account {$user->id} was deactivated and signed out everywhere.");

        return self::SUCCESS;
    }

    private function reactivate(): int
    {
        $user = $this->privilegedTarget();
        // G4: only a deactivated account comes back.
        if ($user->status !== 'deactivated') {
            throw new AppException(409, 'invalid_status', ['status' => (string) $user->status], details: ['status' => $user->status]);
        }
        $user->update(['status' => 'approved']);
        AuditLogger::record('user.reactivate', $user->conference_id ?? $this->conference->id, null, 'user', $user->id);
        $this->info("Account {$user->id} was reactivated.");

        return self::SUCCESS;
    }

    /** Opens an office posting (an officer's role, D27, D31). Any account of the conference may be posted. */
    private function post(): int
    {
        $user = $this->target();
        $input = Validator::make(['office' => $this->option('office'), 'starts_on' => $this->option('starts-on')], [
            'office' => ['required', 'string', 'in:'.implode(',', Access::OFFICERS)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
        ])->validate();
        if ($user->conference_id !== $this->conference->id) {
            throw AppException::notFound();
        }
        $office = Department::query()->where('key', $input['office'])->value('id') ?? throw AppException::notFound('office_not_found');
        $posting = PostingService::open([
            'conference_id' => $this->conference->id, 'user_id' => $user->id, 'post_type' => Posting::TYPE_UNIT,
            'department_id' => (int) $office, 'position' => 'holder', 'starts_on' => $input['starts_on'] ?? null,
        ], null, true, false);
        $this->info("Posting {$posting->id} opened: account {$user->id} holds {$input['office']}.");
        foreach ($posting->warnings as $warning) {
            $this->warn("Warning: {$warning}");
        }

        return self::SUCCESS;
    }

    private function endPosting(): int
    {
        $id = (string) $this->argument('target');
        $posting = ctype_digit($id) ? Posting::query()->find((int) $id) : null;
        if ($posting === null) {
            throw AppException::notFound();
        }
        $holder = User::query()->find($posting->user_id);
        if (! AccountControl::isPrivilegedPosting($posting) && ! ($holder && AccountControl::isPrivileged($holder))) {
            throw AppException::forbidden('not_privileged');
        }
        $endsOn = Validator::make(['ends_on' => $this->option('ends-on')], ['ends_on' => ['nullable', 'date_format:Y-m-d']])
            ->validate()['ends_on'] ?? null;
        $posting = PostingService::end($posting, $endsOn, null, 'console', false);
        $this->info("Posting {$posting->id} ends on {$posting->ends_on?->toDateString()}.");
        foreach ($posting->warnings as $warning) {
            $this->warn("Warning: {$warning}");
        }

        return self::SUCCESS;
    }

    /**
     * L254.2: closes a privileged account's pending deletion request, as the IT admin closes the
     * others: postings ended, deactivated, anonymised, second step and devices cleared.
     */
    private function close(): int
    {
        $id = (string) $this->argument('target');
        $request = ctype_digit($id) ? AccountDeletionRequest::withoutGlobalScope('conference')->whereKey((int) $id)
            ->where(fn ($q) => $q->where('conference_id', $this->conference->id)->orWhereNull('conference_id'))->first() : null;
        $user = $request ? User::query()->find($request->user_id) : null;
        if ($request === null || $user === null) {
            throw AppException::notFound();
        }
        if (! AccountControl::isPrivileged($user)) {
            throw AppException::forbidden('not_privileged');
        }
        if ($user->conference_id === null && $user->status === 'approved' && $this->otherActiveSystemOwners($user) === 0) {
            throw AppException::conflict('last_system_owner');
        }
        AccountDeletions::close($request, null, null);
        $this->info("Request {$request->id} is closed: account {$user->id} is now \"Former user #{$user->id}\", deactivated and signed out everywhere.");

        return self::SUCCESS;
    }

    /** The target account, in this conference or a system owner. */
    private function target(): User
    {
        $key = trim((string) $this->argument('target'));
        if ($key === '') {
            throw AppException::invalid('target_required', 'target');
        }
        $matches = User::query()
            ->where(fn ($q) => $q->where('conference_id', $this->conference->id)->orWhereNull('conference_id'))
            ->where(fn ($q) => ctype_digit($key) ? $q->whereKey((int) $key) : $q->where('email', mb_strtolower($key)))
            ->limit(2)->get();
        if ($matches->count() > 1) {
            throw AppException::conflict('ambiguous_target');
        }

        return $matches->first() ?? throw AppException::notFound();
    }

    /** This command manages privileged accounts only; the rest are managed in the app. */
    private function privilegedTarget(): User
    {
        $user = $this->target();
        if (! AccountControl::isPrivileged($user)) {
            throw AppException::forbidden('not_privileged');
        }

        return $user;
    }

    private function otherActiveSystemOwners(User $user): int
    {
        return DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('model_has_roles.model_type', User::class)->where('roles.name', Access::SYSTEM_OWNER)
            ->where('users.id', '!=', $user->id)->where('users.status', 'approved')->whereNull('users.deleted_at')
            ->count();
    }

    /** Printed once, to this terminal only; never logged. */
    private function printPassword(#[\SensitiveParameter] string $temporary, User $user): void
    {
        $this->line('Temporary password (shown once; the holder replaces it at the first sign-in):');
        $this->line('  '.$temporary);
        $this->line('It expires at '.($user->password_temporary_until?->toIso8601String() ?? '-').'.');
    }
}
