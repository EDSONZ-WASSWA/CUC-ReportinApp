<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\DepartmentUser;
use App\Models\Posting;
use App\Models\User;
use App\Models\ZoneLeader;
use App\Services\AuditLogger;
use App\Support\Access;
use Illuminate\Validation\Rules\Password;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Account administration (section 11.4): officers and the admin create accounts (including
 * departmental ones), edit details, move postings keeping history, retire = deactivate, and
 * reset passwords to a temporary one (no email — shown once).
 */
class UserAdminController extends Controller
{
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
                $term = '%'.str_replace(['%', '_'], '', $request->input('search')).'%';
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
            'zoneLeaderships' => fn ($q) => $q->with('zone')->orderByDesc('starts_on'),
            'departmentMemberships.department:id,key,name',
        ]))]);
    }

    /** Direct account creation by an officer/admin — no registration step needed. */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:32'],
            'role' => ['required', 'string', 'in:'.implode(',', array_diff(array_keys(Access::ROLES), [Access::PLATFORM_OWNER, Access::DELEGATED_USER]))],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'position' => ['nullable', 'string', 'in:district_pastor,associate_pastor'],
            'church_id' => ['nullable', 'integer', 'exists:churches,id'],
            'zone_leader' => ['sometimes', 'boolean'],
            'zone_id' => ['nullable', 'integer', 'exists:zones,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()],
        ]);

        $conferenceId = $request->user()->conference_id;
        $temporary = $input['password'] ?? ('Tmp-'.Str::random(10).'1');

        $user = DB::transaction(function () use ($input, $conferenceId, $temporary, $request) {
            $user = User::create([
                'conference_id' => $conferenceId,
                'name' => $input['name'],
                'email' => strtolower($input['email']),
                'phone' => $input['phone'] ?? null,
                'password' => $temporary,
                'status' => 'approved',
                'must_change_password' => true,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ]);
            $this->assignRole($user, $input['role']);

            if (in_array($input['role'], [Access::DISTRICT_PASTOR, Access::ASSOCIATE_PASTOR], true)) {
                $position = $input['position'] ?? ($input['role'] === Access::DISTRICT_PASTOR ? 'district_pastor' : 'associate_pastor');
                $districtId = (int) ($input['district_id'] ?? throw AppException::invalid('district_required','district_id'));
                $this->openPosting($user, $districtId, $position, null, isset($input['church_id']) ? (int) $input['church_id'] : null);
                // The leadership hat: a district pastor can be created as the leader of the
                // zone/station their district belongs to, in the same transaction.
                if (! empty($input['zone_leader']) && $position === 'district_pastor') {
                    $zoneId = (int) \App\Models\District::query()->whereKey($districtId)->value('zone_id');
                    $led = ZoneLeader::query()->where('zone_id', $zoneId)->whereNull('ends_on')->exists();
                    if ($led) {
                        throw AppException::conflict('zone_leader_taken', ['zone_id' => $zoneId]);
                    }
                    ZoneLeader::create([
                        'conference_id' => $conferenceId, 'zone_id' => $zoneId,
                        'user_id' => $user->id, 'starts_on' => now()->toDateString(),
                    ]);
                    $this->assignRole($user, [Access::ZONE_LEADER]);
                }
            }
            if ($input['role'] === Access::ZONE_LEADER) {
                ZoneLeader::create([
                    'conference_id' => $conferenceId, 'zone_id' => $input['zone_id'] ?? throw AppException::invalid('zone_required','zone_id'),
                    'user_id' => $user->id, 'starts_on' => now()->toDateString(),
                ]);
                // A zone leader is always a district pastor: when the district is given at
                // creation, open the posting in the same step (must sit inside the zone).
                if (! empty($input['district_id'])) {
                    $inZone = \App\Models\District::query()->whereKey((int) $input['district_id'])
                        ->where('zone_id', (int) $input['zone_id'])->exists();
                    if (! $inZone) {
                        throw AppException::invalid('district_not_in_zone', 'district_id');
                    }
                    $this->openPosting($user, (int) $input['district_id'], 'district_pastor');
                    $this->assignRole($user, [Access::DISTRICT_PASTOR]);
                }
            }
            if ($input['role'] === Access::DEPARTMENTAL_DIRECTOR && ! empty($input['department_id'])) {
                DepartmentUser::create(['conference_id' => $conferenceId, 'department_id' => $input['department_id'], 'user_id' => $user->id]);
            }

            AuditLogger::record('user.create', $conferenceId, $request->user()->id, 'user', $user->id, ['role' => $input['role']]);

            return $user;
        });

        return response()->json(['user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church'])), 'temporary_password' => $temporary], 201);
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
        $user->update($input);
        AuditLogger::record('user.update', $user->conference_id, $request->user()->id, 'user', $user->id, ['fields' => array_keys($input)]);

        return response()->json(['user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
    }

    /** Move a pastor: end the current posting (kept as history), open the new one. */
    public function posting(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $input = $request->validate([
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'position' => ['required', 'string', 'in:district_pastor,associate_pastor'],
            'church_id' => ['nullable', 'integer', 'exists:churches,id'],
            'starts_on' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($user, $input, $request) {
            $user->postings()->where('status', 'active')
                ->update(['status' => 'ended', 'ends_on' => $input['starts_on'] ?? now()->toDateString()]);
            $this->openPosting($user, (int) $input['district_id'], $input['position'], $input['starts_on'] ?? null, isset($input['church_id']) ? (int) $input['church_id'] : null);
            // Additive: a posting change must not strip a second role (e.g. departmental).
            $role = $input['position'] === 'district_pastor' ? Access::DISTRICT_PASTOR : Access::ASSOCIATE_PASTOR;
            if (! $user->hasRole($role)) {
                $this->assignRole($user, [$role]);
            }
            AuditLogger::record('user.posting', $user->conference_id, $request->user()->id, 'user', $user->id, [
                'district_id' => $input['district_id'], 'position' => $input['position'],
            ]);
        });

        return response()->json(['user' => $this->detail($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        abort_if($user->id === $request->user()->id, 422, 'You cannot deactivate your own account.');
        $user->update(['status' => 'deactivated']);
        $user->tokens()->delete();
        AuditLogger::record('user.deactivate', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['user' => $this->row($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $user->update(['status' => 'approved']);
        AuditLogger::record('user.reactivate', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['user' => $this->row($user->fresh(['roles', 'postings.district.zone', 'postings.church']))]);
    }

    /** Temporary password shown ONCE to the officer; the user must change it at next login. */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $temporary = 'Tmp-'.Str::random(10).'1';
        $user->update(['password' => $temporary, 'must_change_password' => true]);
        $user->tokens()->delete();
        AuditLogger::record('user.reset_password', $user->conference_id, $request->user()->id, 'user', $user->id);

        return response()->json(['temporary_password' => $temporary]);
    }

    private function openPosting(User $user, int $districtId, string $position, ?string $startsOn = null, ?int $churchId = null): Posting
    {
        if ($position === 'district_pastor') {
            $taken = Posting::query()->where('district_id', $districtId)
                ->where('position', 'district_pastor')->where('status', 'active')
                ->where('user_id', '!=', $user->id)->exists();
            if ($taken) {
                throw AppException::conflict('district_pastor_taken', ['district_id' => $districtId]);
            }
        }

        // An attached church must sit inside the posting's district.
        if ($churchId !== null) {
            $inDistrict = \App\Models\Church::query()
                ->whereKey($churchId)->where('district_id', $districtId)->exists();
            if (! $inDistrict) {
                throw AppException::invalid('church_not_in_district', 'church_id');
            }
        }

        if ($position !== 'associate_pastor') {
            $churchId = null;
        }

        return Posting::create([
            'conference_id' => $user->conference_id,
            'user_id' => $user->id,
            'district_id' => $districtId,
            'church_id' => $churchId,
            'position' => $position,
            'status' => 'active',
            'starts_on' => $startsOn ?? now()->toDateString(),
        ]);
    }

    /** @param  string|array<int, string>  $roles */
    private function assignRole(User $user, string|array $roles): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($user->conference_id ?? 0);
        is_array($roles) ? $user->assignRole($roles) : $user->syncRoles([$roles]);
        $registrar->setPermissionsTeamId($previous);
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
                    'id' => $p->id, 'district' => $p->district?->name, 'zone' => $p->district?->zone?->name,
                    'church' => $p->church?->name, 'church_id' => $p->church_id,
                    'position' => $p->position, 'status' => $p->status,
                    'starts_on' => $p->starts_on, 'ends_on' => $p->ends_on,
                ])->values(),
            'zone_leaderships' => $u->relationLoaded('zoneLeaderships')
                ? $u->zoneLeaderships->map(fn ($z) => ['zone' => $z->zone?->name, 'starts_on' => $z->starts_on, 'ends_on' => $z->ends_on])->values()
                : [],
            'departments' => $u->relationLoaded('departmentMemberships')
                ? $u->departmentMemberships->map(fn ($m) => ['key' => $m->department?->key, 'name' => $m->department?->name])->values()
                : [],
            'must_change_password' => $u->must_change_password,
        ];
    }
}
