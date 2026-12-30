<?php

namespace App\Console\Commands;

use App\Exceptions\AppException;
use App\Models\AccountDeletionRequest;
use App\Models\Conference;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\PrivilegedAccounts;
use App\Services\AuditLogger;
use App\Support\CurrentConference;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * L241.1, L275.4: system owners manage the privileged accounts (the three officers, IT admins and
 * system owners) here and, since phase 10, in the owner portal, through the same service
 * (PrivilegedAccounts); creating a system owner and recovery stay here. The same rules, audit actions and notices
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

    public function handle(PrivilegedAccounts $accounts): int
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
                    'create' => $this->create($accounts),
                    'reset-password' => $this->resetPassword($accounts),
                    'reset-second-step' => $this->resetSecondStep($accounts),
                    'suspend' => $this->suspend($accounts),
                    'unsuspend' => $this->unsuspend($accounts),
                    'deactivate' => $this->deactivate($accounts),
                    'reactivate' => $this->reactivate($accounts),
                    'post' => $this->post($accounts),
                    'end-posting' => $this->endPosting($accounts),
                    'close' => $this->close($accounts),
                    'email' => $this->email($accounts),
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

    private function create(PrivilegedAccounts $accounts): int
    {
        $made = $accounts->create([
            'role' => $this->option('role'), 'name' => $this->option('name'),
            'email' => $this->option('email'), 'phone' => $this->option('phone'),
        ], $this->conference, null, 'console');
        $user = $made['user'];

        $this->info("Account {$user->id} made for {$user->name} ({$made['role']}).");
        $this->printPassword($made['password'], $user);

        return self::SUCCESS;
    }

    private function resetPassword(PrivilegedAccounts $accounts): int
    {
        $user = $this->privilegedTarget();
        $temporary = $accounts->resetPassword($user, null, $this->conference->id);
        $this->info("A temporary password was set on account {$user->id}; every device was signed out.");
        $this->printPassword($temporary, $user->fresh());

        return self::SUCCESS;
    }

    /** L265.6: a privileged account's new email address, as `PUT /admin/users/{id}` changes the others'. */
    private function email(PrivilegedAccounts $accounts): int
    {
        $user = $this->privilegedTarget();
        if (! $accounts->changeEmail($user, $this->option('to'), null, $this->conference->id)) {
            $this->info("Account {$user->id} already has that address; nothing changed.");

            return self::SUCCESS;
        }
        $this->info("The email address of account {$user->id} was changed. The old address was told, and the email code is off for 72 hours.");

        return self::SUCCESS;
    }

    private function resetSecondStep(PrivilegedAccounts $accounts): int
    {
        $user = $this->privilegedTarget();
        $accounts->resetSecondStep($user, $this->option('reason'), null);
        $this->info("The second step of account {$user->id} was reset; every device was signed out. The holder sets it up again at the next sign-in.");

        return self::SUCCESS;
    }

    /** L246.4, with the API's rules; never the last system owner who can sign in. */
    private function suspend(PrivilegedAccounts $accounts): int
    {
        $user = $accounts->suspend($this->privilegedTarget(), $this->option('until'), $this->option('reason'), null);
        $this->info("Account {$user->id} is suspended until the end of {$user->suspended_until?->toDateString()} and was signed out everywhere.");

        return self::SUCCESS;
    }

    private function unsuspend(PrivilegedAccounts $accounts): int
    {
        $user = $accounts->unsuspend($this->privilegedTarget(), null);
        $this->info("Account {$user->id} is no longer suspended.");

        return self::SUCCESS;
    }

    private function deactivate(PrivilegedAccounts $accounts): int
    {
        $user = $this->privilegedTarget();
        $accounts->deactivate($user, null, $this->conference->id);
        $this->info("Account {$user->id} was deactivated and signed out everywhere.");

        return self::SUCCESS;
    }

    private function reactivate(PrivilegedAccounts $accounts): int
    {
        $user = $this->privilegedTarget();
        $accounts->reactivate($user, null, $this->conference->id);
        $this->info("Account {$user->id} was reactivated.");

        return self::SUCCESS;
    }

    /** Opens an office posting (an officer's role, D27, D31). Any account of the conference may be posted. */
    private function post(PrivilegedAccounts $accounts): int
    {
        $user = $this->target();
        $posting = $accounts->post($user, $this->conference, $this->option('office'), $this->option('starts-on'));
        $this->info("Posting {$posting->id} opened: account {$user->id} holds {$this->option('office')}.");
        foreach ($posting->warnings as $warning) {
            $this->warn("Warning: {$warning}");
        }

        return self::SUCCESS;
    }

    private function endPosting(PrivilegedAccounts $accounts): int
    {
        $id = (string) $this->argument('target');
        $posting = ctype_digit($id) ? Posting::query()->find((int) $id) : null;
        if ($posting === null) {
            throw AppException::notFound();
        }
        $posting = $accounts->endPosting($posting, $this->option('ends-on'), null, 'console');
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
    private function close(PrivilegedAccounts $accounts): int
    {
        $id = (string) $this->argument('target');
        $request = ctype_digit($id) ? AccountDeletionRequest::withoutGlobalScope('conference')->whereKey((int) $id)
            ->where(fn ($q) => $q->where('conference_id', $this->conference->id)->orWhereNull('conference_id'))->first() : null;
        if ($request === null || User::query()->find($request->user_id) === null) {
            throw AppException::notFound();
        }
        $user = $accounts->close($request, null);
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

    /** Printed once, to this terminal only; never logged. */
    private function printPassword(#[\SensitiveParameter] string $temporary, User $user): void
    {
        $this->line('Temporary password (shown once; the holder replaces it at the first sign-in):');
        $this->line('  '.$temporary);
        $this->line('It expires at '.($user->password_temporary_until?->toIso8601String() ?? '-').'.');
    }
}
