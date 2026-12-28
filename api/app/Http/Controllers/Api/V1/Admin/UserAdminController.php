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
use App\Services\Accounts\RoleChanges;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Postings\PostingService;
use App\Services\RevokedTokens;
use App\Services\TemporaryPasswordService;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\Rules\PasswordRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'in:'.implode(',', User::STATUSES)],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
        ]);

        $users = User::query()
            ->where('conference_id', $request->user()->conference_id)
            ->with(['roles:id,name', 'postings' => fn ($q) => $q->where('status', 'active')->with('district.zone')])
            ->when($request->filled('search'), function (Builder $q) use ($request) {
                $term = '%'.addcslashes((string) $request->input('search'), '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term));
            })
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->input('status')))
            ->when($request->filled('district'), fn (Builder $q) => $q->whereHas('postings', fn ($p) => $p->where('status', 'active')->where('district_id', (int) $request->input('district'))))
            ->when($request->filled('zone') && ! $request->filled('district'), fn (Builder $q) => $q->whereHas('postings', fn ($p) => $p->where('status', 'active')->whereHas('district', fn ($d) => $d->where('zone_id', (int) $request->input('zone')))))
            ->when($request->filled('role'), fn (Builder $q) => $q->whereHas('roles', fn ($r) => $r->where('name', $request->input('role'))))
            ->orderBy('name')
            ->paginate(25)
            ->through(fn (User $u) => $this->row($u));

        return response()->json($users);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);

        return response()->json(['user' => $this->detail($user->load([
            'roles:id,name',
            'postings' => fn ($q) => $q->with('district.zone')->orderByDesc('starts_on'),
        ]))]);
    }

    /** Direct account creation by an officer/admin — no registration step needed. */
    public function store(Request $request, TemporaryPasswordService $passwords): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
            // Administrator roles are never assigned here; assistant seats and delegations are
            // granted only through /admin/assistants and /admin/delegations, which record who asked.
            'role' => ['required', 'string', 'in:'.implode(',', array_diff(array_keys(Access::ROLES), [
                Access::SYSTEM_OWNER, Access::IT_ADMIN, Access::OFFICER_ASSISTANT, Access::DELEGATED_USER,
            ]))],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'position' => ['nullable', 'string', 'in:district_pastor,associate_pastor,church_treasurer,assistant_treasurer'],
            'church_id' => ['nullable', 'integer', 'exists:churches,id'],
            'zone_leader' => ['sometimes', 'boolean'],
            'zone_id' => ['nullable', 'integer', 'exists:zones,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'password' => ['nullable', 'string', new PasswordRule],
        ]);

        AccountControl::assertCanGrantRole($request->user(), $input['role']);
        $conferenceId = $request->user()->conference_id;
        $temporary = $input['password'] ?? TemporaryPasswordService::generate();

        $warnings = [];
        $user = DB::transaction(function () use ($input, $conferenceId, $temporary, $request, $passwords, &$warnings) {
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
            RoleChanges::grant($user, $input['role'], 'admin', $request->user());

            // Every post is a posting (D31, D40); a new account is saved even when its post breaks the
            // usual pattern, and the warnings come back in the response (and on the to-fix list).
            // One `created` notice for the account, not one per posting (L241.2).
            $open = function (array $a) use ($conferenceId, $user, $request, &$warnings) {
                $posting = PostingService::open(['conference_id' => $conferenceId, 'user_id' => $user->id] + $a, $request->user(), true, false);
                $warnings = [...$warnings, ...$posting->warnings];

                return $posting;
            };
            if (in_array($input['role'], [Access::DISTRICT_PASTOR, Access::ASSOCIATE_PASTOR], true)) {
                $position = $input['position'] ?? ($input['role'] === Access::DISTRICT_PASTOR ? 'district_pastor' : 'associate_pastor');
                $districtId = (int) ($input['district_id'] ?? throw AppException::invalid('district_required', 'district_id'));
                $this->assertChurchInDistrict($input['church_id'] ?? null, $districtId);
                $open(['post_type' => Posting::TYPE_DISTRICT, 'district_id' => $districtId, 'position' => $position, 'church_id' => $input['church_id'] ?? null]);
                if (! empty($input['zone_leader']) && $position === 'district_pastor') {
                    $zoneId = (int) District::query()->whereKey($districtId)->value('zone_id');
                    $open(['post_type' => Posting::TYPE_ZONE, 'zone_id' => $zoneId, 'position' => Posting::ZONE_LEADER]);
                }
            }
            if ($input['role'] === Access::ZONE_LEADER) {
                $zoneId = (int) ($input['zone_id'] ?? throw AppException::invalid('zone_required', 'zone_id'));
                $open(['post_type' => Posting::TYPE_ZONE, 'zone_id' => $zoneId, 'position' => Posting::ZONE_LEADER]);
                if (! empty($input['district_id'])) {
                    $inZone = District::query()->whereKey((int) $input['district_id'])->where('zone_id', $zoneId)->exists();
                    if (! $inZone) {
                        throw AppException::invalid('district_not_in_zone', 'district_id');
                    }
                    $open(['post_type' => Posting::TYPE_DISTRICT, 'district_id' => (int) $input['district_id'], 'position' => Posting::DISTRICT_PASTOR]);
                }
            }
            if ($input['role'] === Access::CHURCH_TREASURER) {
                $churchId = (int) ($input['church_id'] ?? throw AppException::invalid('church_required', 'church_id'));
                $open(['post_type' => Posting::TYPE_CHURCH, 'church_id' => $churchId, 'position' => $input['position'] ?? Posting::CHURCH_TREASURER]);
            }
            if ($input['role'] === Access::DEPARTMENTAL_DIRECTOR && ! empty($input['department_id'])) {
                $open(['post_type' => Posting::TYPE_UNIT, 'department_id' => (int) $input['department_id'], 'position' => 'director']);
            }
            if (in_array($input['role'], Access::OFFICERS, true)) {
                $office = Department::query()->where('key', $input['role'])->value('id');
                if ($office) {
                    $open(['post_type' => Posting::TYPE_UNIT, 'department_id' => (int) $office, 'position' => 'holder']);
                }
            }

            AuditLogger::record('user.create', $conferenceId, $request->user()->id, 'user', $user->id, ['role' => $input['role']]);
            $passwords->announce($user, $request->user(), 'create');
            AccountControl::changed($request->user(), $user, 'created');

            return $user;
        });

        return response()->json([
            'user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church'])),
            'temporary_password' => $temporary,
            'temporary_password_expires_at' => $user->password_temporary_until?->toIso8601String(),
            'warnings' => array_values(array_unique($warnings)),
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

        return response()->json(['user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
    }

    /** Move a pastor: end the current posting (kept as history), open the new one. */
    public function posting(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        $input = $request->validate([
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'position' => ['required', 'string', 'in:district_pastor,associate_pastor'],
            'church_id' => ['nullable', 'integer', 'exists:churches,id'],
            'starts_on' => ['nullable', 'date'],
        ]);

        $posting = DB::transaction(function () use ($user, $input, $request) {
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
            ], $request->user(), true, false);
            AccountControl::changed($request->user(), $user, 'posting_changed', AccountControl::postingBrief($posting));
            AuditLogger::record('user.posting', $user->conference_id, $request->user()->id, 'user', $user->id, [
                'district_id' => $input['district_id'], 'position' => $input['position'], 'warnings' => $posting->warnings,
            ]);

            return $posting;
        });

        return response()->json([
            'user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church'])),
            'warnings' => $posting->warnings,
        ]);
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        abort_if($user->id === $request->user()->id, 422, 'You cannot deactivate your own account.');
        AccountControl::assertCanManage($request->user(), $user);
        // L207.1: the tokens go, each one's hash kept, so a device still bearing one is told why.
        DB::transaction(function () use ($user) {
            $user->update(['status' => 'deactivated']);
            RevokedTokens::revokeAll($user, 'deactivated');
        });
        AuditLogger::record('user.deactivate', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['user' => $this->row($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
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

        return response()->json(['user' => $this->row($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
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
    private function row(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'status' => $u->status,
            'roles' => $u->relationLoaded('roles') ? $u->roles->pluck('name')->values() : [],
            'district' => $u->relationLoaded('postings') ? ($u->postings->first()?->district?->name) : null,
            'zone' => $u->relationLoaded('postings') ? ($u->postings->first()?->district?->zone?->name) : null,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(User $u): array
    {
        return $this->row($u) + [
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
