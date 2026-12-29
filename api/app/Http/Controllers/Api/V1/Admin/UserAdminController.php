<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\Department;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\AccountRows;
use App\Services\Accounts\RoleChanges;
use App\Services\Accounts\Suspensions;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Postings\PostingService;
use App\Services\RevokedTokens;
use App\Services\TemporaryPasswordService;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\Like;
use App\Support\Rules\PasswordRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Account administration (section 11.4): the IT admin creates accounts (including departmental
 * ones), edits details, moves postings keeping history, retires = deactivates, and resets
 * passwords. Every password set here is temporary (D76): shown once to the IT admin, who tells the
 * user; the user must replace it at the first sign-in; it expires unused after 72 hours.
 *
 * L241: privileged accounts (officers, IT admins, system owners) are changed only by system owners
 * (`403 privileged_account`), and every change the IT admin makes to a content account tells its
 * holder and is listed for the officers (AccountControl).
 */
class UserAdminController extends Controller
{
    /** Recorded as changed only in the audit log (L256.8). */
    private const PERSONAL_FIELDS = ['name', 'email', 'phone'];

    /**
     * The roles `POST /admin/users` takes, with D25's steps (L246.2), in the order the picker lists
     * them. `zone` is a zone or the station; `zone_leader` is the "also leads the zone" tick.
     *
     * @var array<string, array{steps: list<string>, optional: list<string>, positions: list<string>}>
     */
    public const ROLE_OPTIONS = [
        Access::DISTRICT_PASTOR => ['steps' => ['zone', 'district'], 'optional' => ['church', 'zone_leader'], 'positions' => [Posting::DISTRICT_PASTOR]],
        Access::ASSOCIATE_PASTOR => ['steps' => ['zone', 'district'], 'optional' => ['church'], 'positions' => [Posting::ASSOCIATE_PASTOR]],
        Access::CHURCH_TREASURER => ['steps' => ['zone', 'district', 'church'], 'optional' => [], 'positions' => Posting::TREASURER_POSITIONS],
        Access::ZONE_LEADER => ['steps' => ['zone'], 'optional' => ['district'], 'positions' => [Posting::ZONE_LEADER]],
        Access::DEPARTMENTAL_DIRECTOR => ['steps' => ['department'], 'optional' => [], 'positions' => ['director']],
        Access::PRESIDENT => ['steps' => [], 'optional' => [], 'positions' => ['holder']],
        Access::EXECUTIVE_SECRETARY => ['steps' => [], 'optional' => [], 'positions' => ['holder']],
        Access::EXECUTIVE_TREASURER => ['steps' => [], 'optional' => [], 'positions' => ['holder']],
    ];

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $conferenceId = $actor->conference_id;
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'in:'.implode(',', User::STATUSES)],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
            'church' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'second_step' => ['nullable', 'string', 'in:enabled,missing'],
            'locked' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', 'in:name,last_login,last_activity'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        [$activitySql, $activityBindings] = AccountRows::activitySql();

        $users = User::query()
            ->select('users.*')
            ->selectRaw("{$activitySql} as last_activity_at", $activityBindings)
            ->where('users.conference_id', $conferenceId)
            ->with(['roles:id,name', 'postings' => fn ($q) => $q->where('status', 'active')->with('district.zone')])
            ->when($request->filled('search'), function (Builder $q) use ($request) {
                $term = '%'.Like::escape((string) $request->input('search')).'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term));
            })
            ->when($request->filled('status'), fn (Builder $q) => $q->where('users.status', $request->input('status')))
            ->when($request->filled('district'), fn (Builder $q) => $q->whereHas('postings', fn ($p) => $p->where('status', 'active')->where('district_id', (int) $request->input('district'))))
            // L262.4: a current posting to the zone itself, or to a district or a church in it today.
            ->when($request->filled('zone') && ! $request->filled('district'), function (Builder $q) use ($request) {
                $zone = (int) $request->input('zone');
                $q->whereHas('postings', fn ($p) => $p->current()->where(fn ($w) => $w->where('postings.zone_id', $zone)
                    ->orWhereHas('district', fn ($d) => $d->where('zone_id', $zone))
                    ->orWhereHas('church', fn ($c) => $c->whereHas('district', fn ($d) => $d->where('zone_id', $zone)))));
            })
            ->when($request->filled('church'), fn (Builder $q) => $q->whereHas('postings', fn ($p) => $p->current()->where('church_id', (int) $request->input('church'))))
            ->when($request->filled('department'), fn (Builder $q) => $q->whereHas('postings', fn ($p) => $p->current()->where('post_type', Posting::TYPE_UNIT)->where('department_id', (int) $request->input('department'))))
            ->when($request->filled('role'), fn (Builder $q) => $q->whereHas('roles', fn ($r) => $r->where('name', $request->input('role'))))
            ->when(($input['second_step'] ?? null) === 'enabled', fn (Builder $q) => $q->whereNotNull('users.totp_confirmed_at'))
            ->when(($input['second_step'] ?? null) === 'missing', fn (Builder $q) => $q->whereNull('users.totp_confirmed_at')
                ->whereHas('roles', fn ($r) => $r->whereIn('name', [...SecondStep::requiredRoles(), ...SecondStep::extraRoles($conferenceId)])))
            ->when($request->boolean('locked'), fn (Builder $q) => $q->whereExists(fn ($e) => $e->from('sign_in_locks')
                ->whereColumn('sign_in_locks.user_id', 'users.id')->where('sign_in_locks.locked_until', '>', now())))
            // Newest first; MariaDB sorts nulls (never signed in) last in a descending order.
            ->when(($input['sort'] ?? 'name') === 'last_login', fn (Builder $q) => $q->orderByDesc('users.last_login_at'))
            ->when(($input['sort'] ?? 'name') === 'last_activity', fn (Builder $q) => $q->orderByDesc('last_activity_at'))
            ->orderBy('users.name')->orderBy('users.id')
            ->paginate((int) ($input['per_page'] ?? 25));

        $locked = AccountRows::lockedIds($users->getCollection()->pluck('id')->all());
        $privileged = AccountControl::privilegedIds($users->getCollection());

        return response()->json($users->through(fn (User $u) => AccountRows::row($u, $actor, $locked, $privileged)));
    }

    /**
     * D25's cascade per role (L246.2): which steps and positions the new-account, change-posting,
     * Teams and transfer pickers ask. Privileged roles are listed but only the system owners may
     * create them (L241.1).
     */
    public function formOptions(Request $request): JsonResponse
    {
        $privileged = AccountControl::canManagePrivileged($request->user());

        return response()->json(['roles' => collect(self::ROLE_OPTIONS)->map(fn (array $o, string $role) => [
            'role' => $role,
            'label' => Access::ROLES[$role],
            'steps' => $o['steps'],
            'optional' => $o['optional'],
            'positions' => $o['positions'],
            'privileged' => AccountControl::isPrivilegedRole($role),
            'can_create' => ! AccountControl::isPrivilegedRole($role) || $privileged,
        ])->values()]);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);

        return response()->json(['user' => $this->detail($user->load([
            'roles:id,name',
            'postings' => fn ($q) => $q->with('district.zone')->orderByDesc('starts_on'),
        ]), $request->user())]);
    }

    /** Direct account creation by an officer/admin — no registration step needed. */
    public function store(Request $request, TemporaryPasswordService $passwords): JsonResponse
    {
        $conferenceId = $request->user()->conference_id;
        $inConference = fn (string $table) => Rule::exists($table, 'id')->where('conference_id', $conferenceId)->whereNull('deleted_at');
        $input = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
            // Administrator roles are never assigned here; assistant seats and delegations are
            // granted only through /admin/assistants and /admin/delegations, which record who asked.
            'role' => ['required', 'string', Rule::in(array_keys(self::ROLE_OPTIONS))],
            'district_id' => ['nullable', 'integer', $inConference('districts')],
            'position' => ['nullable', 'string', Rule::in(array_values(array_unique(array_merge(...array_column(self::ROLE_OPTIONS, 'positions')))))],
            'church_id' => ['nullable', 'integer', $inConference('churches')],
            'zone_leader' => ['sometimes', 'boolean'],
            'zone_id' => ['nullable', 'integer', $inConference('zones')],
            'department_id' => ['nullable', 'integer', $inConference('departments')],
            'password' => ['nullable', 'string', new PasswordRule],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $role = $input['role'];
        $position = $input['position'] ?? null;
        // A pastor's role takes either pastor position, as before; every other role only its own.
        $positions = in_array($role, [Access::DISTRICT_PASTOR, Access::ASSOCIATE_PASTOR], true) ? Posting::PASTOR_POSITIONS : self::ROLE_OPTIONS[$role]['positions'];
        if ($position !== null && ! in_array($position, $positions, true)) {
            throw AppException::invalid('invalid_position', 'position');
        }

        AccountControl::assertCanGrantRole($request->user(), $role);
        if (! empty($input['zone_id']) && ! empty($input['district_id'])
            && ! District::query()->whereKey((int) $input['district_id'])->where('zone_id', (int) $input['zone_id'])->exists()) {
            throw AppException::invalid('district_not_in_zone', 'district_id');
        }
        $temporary = $input['password'] ?? TemporaryPasswordService::generate();
        $acknowledge = $request->boolean('acknowledge_warnings');

        $warnings = [];
        $user = DB::transaction(function () use ($input, $role, $position, $conferenceId, $temporary, $request, $passwords, $acknowledge, &$warnings) {
            $user = User::create([
                'conference_id' => $conferenceId,
                'name' => $input['name'],
                'email' => strtolower($input['email']),
                'phone' => $input['phone'] ?? null,
                ...TemporaryPasswordService::attributes($temporary),
                'status' => 'approved',
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ]);
            RoleChanges::grant($user, $role, 'admin', $request->user());

            // Every post is a posting (D31, D40). The postings are opened with their warnings
            // collected; unless the caller acknowledged them (L259.1), any warning answers 409
            // posting_warnings below and the whole account is rolled back. One `created` notice
            // for the account, not one per posting (L241.2).
            $open = function (array $a) use ($conferenceId, $user, $request, &$warnings) {
                $posting = PostingService::open(['conference_id' => $conferenceId, 'user_id' => $user->id] + $a, $request->user(), true, false);
                $warnings = [...$warnings, ...$posting->warnings];

                return $posting;
            };
            if (in_array($role, [Access::DISTRICT_PASTOR, Access::ASSOCIATE_PASTOR], true)) {
                $position ??= $role === Access::DISTRICT_PASTOR ? 'district_pastor' : 'associate_pastor';
                $districtId = (int) ($input['district_id'] ?? throw AppException::invalid('district_required', 'district_id'));
                $this->assertChurchInDistrict($input['church_id'] ?? null, $districtId);
                $open(['post_type' => Posting::TYPE_DISTRICT, 'district_id' => $districtId, 'position' => $position, 'church_id' => $input['church_id'] ?? null]);
                if (! empty($input['zone_leader']) && $position === 'district_pastor') {
                    $zoneId = (int) District::query()->whereKey($districtId)->value('zone_id');
                    $open(['post_type' => Posting::TYPE_ZONE, 'zone_id' => $zoneId, 'position' => Posting::ZONE_LEADER]);
                }
            }
            if ($role === Access::ZONE_LEADER) {
                $zoneId = (int) ($input['zone_id'] ?? throw AppException::invalid('zone_required', 'zone_id'));
                $open(['post_type' => Posting::TYPE_ZONE, 'zone_id' => $zoneId, 'position' => Posting::ZONE_LEADER]);
                if (! empty($input['district_id'])) {
                    $open(['post_type' => Posting::TYPE_DISTRICT, 'district_id' => (int) $input['district_id'], 'position' => Posting::DISTRICT_PASTOR]);
                }
            }
            if ($role === Access::CHURCH_TREASURER) {
                $churchId = (int) ($input['church_id'] ?? throw AppException::invalid('church_required', 'church_id'));
                if (! empty($input['district_id'])) {
                    $this->assertChurchInDistrict($churchId, (int) $input['district_id']);
                }
                $open(['post_type' => Posting::TYPE_CHURCH, 'church_id' => $churchId, 'position' => $position ?? Posting::CHURCH_TREASURER]);
            }
            if ($role === Access::DEPARTMENTAL_DIRECTOR && ! empty($input['department_id'])) {
                $open(['post_type' => Posting::TYPE_UNIT, 'department_id' => (int) $input['department_id'], 'position' => 'director']);
            }
            if (in_array($role, Access::OFFICERS, true)) {
                $office = Department::query()->where('key', $role)->value('id');
                if ($office) {
                    $open(['post_type' => Posting::TYPE_UNIT, 'department_id' => (int) $office, 'position' => 'holder']);
                }
            }
            $warnings = array_values(array_unique($warnings));
            if ($warnings !== [] && ! $acknowledge) {
                throw new AppException(409, 'posting_warnings', details: ['warnings' => $warnings]);
            }

            AuditLogger::record('user.create', $conferenceId, $request->user()->id, 'user', $user->id, ['role' => $role]);
            $passwords->announce($user, $request->user(), 'create');
            AccountControl::changed($request->user(), $user, 'created');

            return $user;
        });

        return response()->json([
            'user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user()),
            'temporary_password' => $temporary,
            'temporary_password_expires_at' => $user->password_temporary_until?->toIso8601String(),
            'warnings' => $warnings,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $input = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'email' => ['sometimes', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
            'language' => ['nullable', 'string', 'max:8'],
        ]);
        AccountControl::assertCanManage($request->user(), $user);
        if (array_key_exists('email', $input)) {
            $input['email'] = mb_strtolower((string) $input['email']);
        }
        $oldEmail = $user->email;
        $before = $user->only(array_keys($input));
        $user->update($input);
        $changed = array_keys(array_filter($input, fn ($value, $key) => (string) ($before[$key] ?? '') !== (string) ($value ?? ''), ARRAY_FILTER_USE_BOTH));
        // G14, L256.8: name, email and phone are recorded as changed only, never their values (the
        // log outlives an account closed under L254); other fields keep before and after.
        $values = array_diff($changed, self::PERSONAL_FIELDS);
        AuditLogger::record('user.update', $user->conference_id, $request->user()->id, 'user', $user->id, [
            'changed' => array_values($changed),
            'before' => (object) array_intersect_key($before, array_flip($values)),
            'after' => (object) array_intersect_key($input, array_flip($values)),
        ]);
        // L238.7: someone else changed the email, so the email fallback is off for 72 hours and the
        // old address is told (G14); the holder is told too (L241.2).
        if (in_array('email', $changed, true) && mb_strtolower((string) $oldEmail) !== mb_strtolower((string) $user->email)
            && $request->user()->id !== $user->id) {
            SecondStep::emailChangedByOther($user, $oldEmail, $request->user());
            AccountControl::changed($request->user(), $user, 'email_changed');
        }

        return response()->json(['user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user())]);
    }

    /**
     * Move a pastor: end the current posting (kept as history), open the new one. A move that breaks
     * the usual pattern answers 409 posting_warnings unless acknowledged (L259.1); nothing changes.
     */
    public function posting(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        $conferenceId = $request->user()->conference_id;
        $input = $request->validate([
            'district_id' => ['required', 'integer', Rule::exists('districts', 'id')->where('conference_id', $conferenceId)->whereNull('deleted_at')],
            'position' => ['required', 'string', 'in:district_pastor,associate_pastor'],
            'church_id' => ['nullable', 'integer', Rule::exists('churches', 'id')->where('conference_id', $conferenceId)->whereNull('deleted_at')],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $acknowledge = $request->boolean('acknowledge_warnings');

        $posting = DB::transaction(function () use ($user, $input, $request, $acknowledge) {
            // Only the district pastorate moves; zone, church and unit postings stay. The old posting
            // ends through the postings service, so roles stay in step (D31).
            $endsOn = $input['starts_on'] ?? ConferenceClock::today();
            $user->postings()->activePastorate()->get()
                ->each(fn (Posting $p) => PostingService::end($p, $endsOn, $request->user(), 'moved', false));
            $this->assertChurchInDistrict($input['church_id'] ?? null, (int) $input['district_id']);
            $posting = PostingService::open([
                'conference_id' => $user->conference_id, 'user_id' => $user->id, 'post_type' => Posting::TYPE_DISTRICT,
                'district_id' => (int) $input['district_id'], 'position' => $input['position'],
                'church_id' => $input['church_id'] ?? null, 'starts_on' => $input['starts_on'] ?? null,
            ], $request->user(), $acknowledge, false);
            AccountControl::changed($request->user(), $user, 'posting_changed', AccountControl::postingBrief($posting));
            AuditLogger::record('user.posting', $user->conference_id, $request->user()->id, 'user', $user->id, [
                'district_id' => $input['district_id'], 'position' => $input['position'], 'warnings' => $posting->warnings,
            ]);

            return $posting;
        });

        return response()->json([
            'user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user()),
            'warnings' => $posting->warnings,
        ]);
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        abort_if($user->id === $request->user()->id, 422, 'You cannot deactivate your own account.');
        AccountControl::assertCanManage($request->user(), $user);
        // L207.1: the tokens go, each one's hash kept, so a device still bearing one is told why. A
        // suspended account may be deactivated too; its suspension ends with it (L259.4).
        DB::transaction(function () use ($user) {
            Suspensions::clearOnDeactivate($user);
            $user->forceFill(['status' => 'deactivated'])->save();
            RevokedTokens::revokeAll($user, 'deactivated');
        });
        AuditLogger::record('user.deactivate', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['user' => AccountRows::row($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user())]);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        // G4: only a deactivated account comes back; a pending or rejected registration is approved
        // through the approvals, never here.
        if ($user->status !== 'deactivated') {
            throw new AppException(409, 'invalid_status', ['status' => (string) $user->status], details: ['status' => $user->status]);
        }
        $user->update(['status' => 'approved']);
        AuditLogger::record('user.reactivate', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['user' => AccountRows::row($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user())]);
    }

    /** L246.4: until a date (its last day), with a reason; every device is signed out and wiped. */
    public function suspend(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        Suspensions::suspend($user, $request->input('until'), $request->input('reason'), $request->user());

        return response()->json(['user' => AccountRows::row($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user())]);
    }

    /** Back to approved (L259.4: the only way out of a suspension). */
    public function unsuspend(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        Suspensions::unsuspend($user, $request->user());

        return response()->json(['user' => AccountRows::row($user->fresh(['roles', 'postings.district.zone', 'postings.church']), $request->user())]);
    }

    /**
     * A temporary password (D76), chosen by the IT admin or generated, shown ONCE; the user must
     * replace it at the next sign-in, and every device is signed out now.
     */
    public function resetPassword(Request $request, User $user, TemporaryPasswordService $passwords): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        $input = $request->validate([
            'password' => ['nullable', 'string', new PasswordRule],
        ]);
        $temporary = $input['password'] ?? TemporaryPasswordService::generate();
        DB::transaction(function () use ($user, $temporary, $request, $passwords) {
            $passwords->reset($user, $temporary, $request->user());
            AuditLogger::record('user.reset_password', $user->conference_id, $request->user()->id, 'user', $user->id);
            AccountControl::changed($request->user(), $user, 'password_reset');
        });

        return response()->json([
            'temporary_password' => $temporary,
            'temporary_password_expires_at' => $user->password_temporary_until?->toIso8601String(),
        ]);
    }

    /** An attached church must sit inside the posting's district. */
    private function assertChurchInDistrict(mixed $churchId, int $districtId): void
    {
        if ($churchId !== null && ! Church::query()->whereKey((int) $churchId)->where('district_id', $districtId)->exists()) {
            throw AppException::invalid('church_not_in_district', 'church_id');
        }
    }

    private function ownConference(Request $request, User $user): void
    {
        abort_unless($user->conference_id === $request->user()->conference_id, 404);
    }

    /** @return array<string, mixed> */
    private function detail(User $u, ?User $actor): array
    {
        return AccountRows::row($u, $actor) + [
            'suspension_reason' => $u->status === 'suspended' ? $u->suspension_reason : null,
            'postings' => ($u->relationLoaded('postings') ? $u->postings : $u->postings()->with(['district.zone', 'church'])->orderByDesc('starts_on')->get())
                ->map(fn ($p) => [
                    'id' => $p->id, 'post_type' => $p->post_type, 'district' => $p->district?->name, 'zone' => $p->district?->zone?->name,
                    'church' => $p->church?->name, 'church_id' => $p->church_id,
                    'position' => $p->position, 'status' => $p->status,
                    'starts_on' => $p->starts_on, 'ends_on' => $p->ends_on,
                ])->values(),
            'zone_leaderships' => $u->postings()->where('post_type', Posting::TYPE_ZONE)->with('zone')->orderByDesc('starts_on')->get()
                ->map(fn ($z) => ['zone' => $z->zone?->name, 'starts_on' => $z->starts_on?->toDateString(), 'ends_on' => $z->ends_on?->toDateString()])->values(),
            'departments' => $u->postings()->current()->where('post_type', Posting::TYPE_UNIT)->with('unit')->get()
                ->map(fn ($m) => ['key' => $m->unit?->key, 'name' => $m->unit?->name])->values(),
            'must_change_password' => $u->must_change_password,
            'password_temporary_until' => $u->password_temporary_until?->toIso8601String(),
        ];
    }
}
