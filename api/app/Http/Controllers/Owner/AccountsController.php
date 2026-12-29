<?php

namespace App\Http\Controllers\Owner;

use App\Exceptions\AppException;
use App\Models\Conference;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\AccountDeletions;
use App\Services\Accounts\PrivilegedAccounts;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Support\Access;
use App\Support\CurrentConference;
use App\Support\Owner\PortalAccess;
use App\Support\Owner\PortalPlaces;
use App\Support\Settings\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/accounts` (L275): the privileged accounts of every conference, with the actions of
 * `users:privileged` through the same service. Each action has a confirm page naming the account
 * and the change, never one's own account, and is audited as the API's action is, with
 * `via: portal`, plus `portal.account.<action> {account_id}`. Owners are created at the console.
 * L283.7: every action checks `accounts.privileged.manage` in the system owners' team, so a portal
 * account without it gets a 403 page. L283.8: a confirm page writes `portal.view`.
 */
final class AccountsController extends OwnerController
{
    public const ACTIONS = ['reset-password', 'reset-second-step', 'suspend', 'unsuspend', 'deactivate', 'reactivate', 'post', 'email', 'close'];

    /** Roles the portal may create (L275.4: never a system owner). */
    public const CREATABLE = [Access::IT_ADMIN, ...Access::OFFICERS];

    public function __construct(private readonly PrivilegedAccounts $accounts) {}

    public function index(Request $request): Response
    {
        $this->manager();
        $ids = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)->whereIn('roles.name', AccountControl::PRIVILEGED_ROLES)
            ->distinct()->pluck('model_has_roles.model_id');
        $users = User::query()->whereIn('id', $ids)->with('conference:id,name')->orderBy('conference_id')->orderBy('name')->get();

        return $this->page($request, 'accounts', [], 'accounts', [
            'title' => __('owner.nav.accounts'),
            'users' => $users,
            'roles' => SecondStep::roleNamesOf($users),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->manager();

        return $this->page($request, 'accounts', [], 'account-new', [
            'title' => __('owner.accounts.new'),
            'roles' => self::CREATABLE,
            'conferences' => Conference::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        return $this->attempt(function () use ($request) {
            $conference = Conference::query()->find((int) $request->input('conference_id'))
                ?? throw AppException::invalid('validation_failed', 'conference_id', message: __('owner.accounts.conference_required'));
            $owner = $this->manager();
            $made = $this->within($conference->id, fn () => $this->accounts->create(
                $request->only(['role', 'name', 'email', 'phone']), $conference, $owner, 'portal', self::CREATABLE,
            ));
            AuditLogger::record('portal.account.create', $made['user']->conference_id, $owner->id, 'user', $made['user']->id,
                ['account_id' => $made['user']->id]);

            return $this->view('account-password', [
                'page' => 'accounts', 'title' => __('owner.accounts.created'), 'account' => $made['user'], 'password' => $made['password'],
            ]);
        }, '/accounts/new');
    }

    public function show(Request $request, int $account): Response
    {
        $user = $this->privileged($account);
        $roles = SecondStep::roleNames($user);
        $secondStep = SecondStep::enabled($user);
        $deletion = AccountDeletions::pendingOf($user);
        $self = $user->id === $this->owner()->id;

        return $this->page($request, 'accounts', [], 'account', [
            'title' => $user->name,
            'account' => $user,
            'roles' => $roles,
            'secondStep' => $secondStep,
            'postings' => PortalPlaces::postings($user),
            'deletion' => $deletion,
            'self' => $self,
            'actions' => $self ? [] : self::offered($user, $roles, $secondStep, $deletion !== null),
        ]);
    }

    /**
     * L283.16: the actions that apply to the account as it is now: suspend or lift the suspension,
     * deactivate or reactivate, the second step only when there is one, an office posting only for
     * an account that can hold one (a conference account that is not an IT admin or system owner,
     * D19), closing only with a pending deletion request. A deactivated account can only come back.
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public static function offered(User $user, array $roles, bool $secondStep, bool $deletionPending): array
    {
        $status = (string) $user->status;
        if ($status === 'deactivated') {
            return ['reactivate'];
        }
        $canHoldOffice = $user->conference_id !== null && array_intersect($roles, Access::ADMIN_ROLES) === [];

        return array_values(array_filter(self::ACTIONS, fn (string $action) => match ($action) {
            'reset-password', 'email', 'deactivate' => true,
            'reset-second-step' => $secondStep,
            'suspend' => $status === 'approved',
            'unsuspend' => $status === 'suspended',
            'reactivate' => false,
            'post' => $canHoldOffice,
            'close' => $deletionPending,
            default => false,
        }));
    }

    /** The confirm page: names the account and the change, and holds the POST form. */
    public function confirm(Request $request, int $account, string $action): Response|RedirectResponse
    {
        $user = $this->privileged($account);
        if ($user->id === $this->owner()->id) {
            return redirect('/accounts/'.$user->id)->withErrors(['action' => __('cuc.errors.self_action')]);
        }

        return $this->page($request, 'accounts', [], 'account-confirm', [
            'title' => __("owner.accounts.action.{$action}"), 'account' => $user, 'action' => $action,
            'offices' => Access::OFFICERS,
        ], ['confirm' => $action, 'account_id' => $user->id]);
    }

    public function act(Request $request, int $account, string $action): Response|RedirectResponse
    {
        $user = $this->privileged($account);
        $owner = $this->owner();
        $auditConference = (int) ($user->conference_id ?? Settings::instance()->homeConferenceId());

        return $this->attempt(function () use ($request, $user, $owner, $action, $auditConference) {
            $password = $this->within($auditConference, fn () => match ($action) {
                'reset-password' => $this->accounts->resetPassword($user, $owner, $auditConference),
                'reset-second-step' => tap(null, fn () => $this->accounts->resetSecondStep($user, $request->input('reason'), $owner)),
                'suspend' => tap(null, fn () => $this->accounts->suspend($user, $request->input('until'), $request->input('reason'), $owner)),
                'unsuspend' => tap(null, fn () => $this->accounts->unsuspend($user, $owner)),
                'deactivate' => tap(null, fn () => $this->accounts->deactivate($user, $owner, $auditConference)),
                'reactivate' => tap(null, fn () => $this->accounts->reactivate($user, $owner, $auditConference)),
                'post' => tap(null, fn () => $this->accounts->post($user, Conference::query()->findOrFail($user->conference_id ?? 0),
                    $request->input('office'), $request->input('starts_on') ?: null, $owner)),
                'email' => tap(null, fn () => $this->accounts->changeEmail($user, $request->input('email'), $owner, $auditConference)),
                'close' => tap(null, fn () => $this->accounts->close(
                    AccountDeletions::pendingOf($user) ?? throw AppException::notFound(), $owner)),
            });
            AuditLogger::record('portal.account.'.str_replace('-', '_', $action), $user->conference_id, $owner->id, 'user', $user->id,
                ['account_id' => $user->id]);
            if (is_string($password)) {
                return $this->view('account-password', [
                    'page' => 'accounts', 'title' => __('owner.accounts.action.reset-password'), 'account' => $user->fresh(), 'password' => $password,
                ]);
            }

            return redirect('/accounts/'.$user->id)->with('status', __('owner.accounts.done.'.$action));
        }, '/accounts/'.$user->id.'/confirm/'.$action);
    }

    public function endPosting(Request $request, int $account, int $posting): RedirectResponse|Response
    {
        $user = $this->privileged($account);
        $row = Posting::withoutGlobalScope('conference')->where('user_id', $user->id)->findOrFail($posting);
        $owner = $this->owner();

        return $this->attempt(function () use ($request, $user, $row, $owner) {
            $this->within((int) $row->conference_id, fn () => $this->accounts->endPosting($row, $request->input('ends_on') ?: null, $owner, 'portal'));
            AuditLogger::record('portal.account.end_posting', $user->conference_id, $owner->id, 'user', $user->id,
                ['account_id' => $user->id]);

            return redirect('/accounts/'.$user->id)->with('status', __('owner.accounts.done.end-posting'));
        }, '/accounts/'.$user->id);
    }

    /** The signed-in owner, when they may manage privileged accounts; else a 403 page (L283.7). */
    private function manager(): User
    {
        $owner = $this->owner();
        abort_unless(PortalAccess::can($owner, 'accounts.privileged.manage'), 403);

        return $owner;
    }

    /** A privileged account, else 404 (the others are managed in the app); the caller may manage it. */
    private function privileged(int $id): User
    {
        $this->manager();
        $user = User::query()->findOrFail($id);
        abort_unless(AccountControl::isPrivileged($user), 404);

        return $user;
    }

    /** The service's entries carry `via: portal` and run in the account's conference. */
    private function within(int $conferenceId, callable $callback): mixed
    {
        return app(CurrentConference::class)->within($conferenceId, fn () => AuditLogger::within(['via' => 'portal'], $callback));
    }
}
