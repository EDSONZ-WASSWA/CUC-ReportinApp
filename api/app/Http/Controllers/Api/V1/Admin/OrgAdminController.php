<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Delegation;
use App\Models\Department;
use App\Models\DepartmentUser;
use App\Models\District;
use App\Models\Form;
use App\Models\OfficerAssistant;
use App\Models\Posting;
use App\Models\User;
use App\Models\Zone;
use App\Models\ZoneLeader;
use App\Services\AuditLogger;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;

/**
 * Organisation administration: departments + members, zone leadership history, officer
 * assistants (narrowed permissions JSON), and delegations with expiry.
 */
class OrgAdminController extends Controller
{
    // ---- Departments (departments.create) ----

    public function departments(Request $request): JsonResponse
    {
        $departments = Department::query()->withCount('members')->orderBy('sort')->orderBy('name')->get();

        return response()->json(['data' => $departments->map(fn (Department $d) => [
            'id' => $d->id, 'key' => $d->key, 'name' => $d->name, 'sort' => $d->sort, 'members' => $d->members_count,
        ])]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $input = $request->validate([
            'key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'name' => ['required', 'string', 'max:200'],
        ]);
        $department = Department::create($input + ['conference_id' => $request->user()->conference_id]);
        AuditLogger::record('department.create', $department->conference_id, $request->user()->id, 'department', $department->id, $input);

        return response()->json(['department' => $department->only('id', 'key', 'name')], 201);
    }

    public function updateDepartment(Request $request, Department $department): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:200']]);
        $department->update($input);
        AuditLogger::record('department.update', $department->conference_id, $request->user()->id, 'department', $department->id, $input);

        return response()->json(['department' => $department->only('id', 'key', 'name')]);
    }

    public function departmentMembers(Request $request, Department $department): JsonResponse
    {
        $members = $department->members()->with('user:id,name,email,phone,status')->get()
            ->map(fn (DepartmentUser $m) => [
                'id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->user?->name,
                'email' => $m->user?->email, 'status' => $m->user?->status, 'role' => $m->role,
            ])->values();

        return response()->json(['data' => $members]);
    }

    public function addDepartmentMember(Request $request, Department $department): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['nullable', 'string', 'max:16'],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);

        $member = DepartmentUser::query()->withTrashed()
            ->where('department_id', $department->id)->where('user_id', $user->id)->first();
        if ($member?->trashed()) {
            $member->restore();
        } elseif (! $member) {
            DepartmentUser::create([
                'conference_id' => $request->user()->conference_id,
                'department_id' => $department->id,
                'user_id' => $user->id,
                'role' => $input['role'] ?? 'director',
            ]);
        }
        $this->ensureRole($user, Access::DEPARTMENTAL_DIRECTOR);
        AuditLogger::record('department.member_add', $department->conference_id, $request->user()->id, 'department', $department->id, ['user_id' => $user->id]);

        return response()->json(['ok' => true], 201);
    }

    public function removeDepartmentMember(Request $request, Department $department, User $user): JsonResponse
    {
        $department->members()->where('user_id', $user->id)->delete();
        AuditLogger::record('department.member_remove', $department->conference_id, $request->user()->id, 'department', $department->id, ['user_id' => $user->id]);

        return response()->json(['ok' => true]);
    }

    // ---- Zone leaders (users.update) ----

    public function zoneLeaders(Request $request): JsonResponse
    {
        $leaders = ZoneLeader::query()->with(['zone:id,code,name', 'user:id,name,email'])->orderByDesc('starts_on')->get()
            ->map(fn (ZoneLeader $l) => [
                'id' => $l->id, 'zone' => ['id' => $l->zone_id, 'name' => $l->zone?->name, 'code' => $l->zone?->code],
                'user' => ['id' => $l->user_id, 'name' => $l->user?->name, 'email' => $l->user?->email],
                'starts_on' => $l->starts_on, 'ends_on' => $l->ends_on,
            ])->values();

        return response()->json(['data' => $leaders]);
    }

    public function assignZoneLeader(Request $request): JsonResponse
    {
        $input = $request->validate([
            'zone_id' => ['required', 'integer', 'exists:zones,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'starts_on' => ['nullable', 'date'],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);
        $zone = Zone::findOrFail($input['zone_id']);

        // A zone leader is always a district pastor of the zone: either they already
        // hold an active pastorate in one of the zone's districts, or the assignment
        // names the district to post them to in the same transaction.
        $pastorInZone = $user->postings()->where('status', 'active')
            ->where('position', 'district_pastor')
            ->whereHas('district', fn ($d) => $d->where('zone_id', $zone->id))
            ->exists();
        if (! $pastorInZone) {
            if (empty($input['district_id'])) {
                throw AppException::invalid('zone_leader_needs_district', 'district_id');
            }
            $inZone = District::query()->whereKey((int) $input['district_id'])->where('zone_id', $zone->id)->exists();
            if (! $inZone) {
                throw AppException::invalid('district_not_in_zone', 'district_id');
            }
        }

        $leader = \Illuminate\Support\Facades\DB::transaction(function () use ($input, $user, $zone, $request, $pastorInZone) {
            ZoneLeader::query()->where('zone_id', $zone->id)->whereNull('ends_on')
                ->update(['ends_on' => $input['starts_on'] ?? now()->toDateString()]);
            $leader = ZoneLeader::create([
                'conference_id' => $request->user()->conference_id,
                'zone_id' => $zone->id,
                'user_id' => $user->id,
                'starts_on' => $input['starts_on'] ?? now()->toDateString(),
            ]);
            if (! $pastorInZone) {
                $taken = Posting::query()->where('district_id', (int) $input['district_id'])
                    ->where('position', 'district_pastor')->where('status', 'active')
                    ->where('user_id', '!=', $user->id)->exists();
                if ($taken) {
                    throw AppException::conflict('district_pastor_taken', ['district_id' => (int) $input['district_id']]);
                }
                Posting::create([
                    'conference_id' => $request->user()->conference_id,
                    'user_id' => $user->id,
                    'district_id' => (int) $input['district_id'],
                    'position' => 'district_pastor',
                    'status' => 'active',
                    'starts_on' => $input['starts_on'] ?? now()->toDateString(),
                ]);
                $this->ensureRole($user, Access::DISTRICT_PASTOR);
            }
            $this->ensureRole($user, Access::ZONE_LEADER);

            return $leader;
        });
        AuditLogger::record('zone_leader.assign', $request->user()->conference_id, $request->user()->id, 'zone', $zone->id, ['user_id' => $user->id]);

        return response()->json(['leader' => ['id' => $leader->id, 'zone_id' => $leader->zone_id, 'user_id' => $leader->user_id, 'starts_on' => $leader->starts_on]], 201);
    }

    public function endZoneLeader(Request $request, ZoneLeader $zoneLeader): JsonResponse
    {
        $input = $request->validate(['ends_on' => ['nullable', 'date']]);
        $zoneLeader->update(['ends_on' => $input['ends_on'] ?? now()->toDateString()]);
        AuditLogger::record('zone_leader.end', $zoneLeader->conference_id, $request->user()->id, 'zone', $zoneLeader->zone_id, ['user_id' => $zoneLeader->user_id]);

        return response()->json(['ok' => true]);
    }

    // ---- Officer assistants ----

    public function assistants(Request $request): JsonResponse
    {
        $rows = OfficerAssistant::query()
            ->with(['assistant:id,name,email', 'officer:id,name'])
            ->orderByDesc('created_at')->get()
            ->map(fn (OfficerAssistant $a) => [
                'id' => $a->id,
                'assistant' => ['id' => $a->assistant_user_id, 'name' => $a->assistant?->name, 'email' => $a->assistant?->email],
                'officer' => ['id' => $a->officer_user_id, 'name' => $a->officer?->name],
                'permissions' => $a->permissions ?? Access::grants()[Access::OFFICER_ASSISTANT],
            ])->values();

        return response()->json(['data' => $rows]);
    }

    public function storeAssistant(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'in:'.implode(',', Access::PERMISSIONS)],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);

        // The role grant is the ceiling — a JSON entry outside it is meaningless.
        $ceiling = Access::grants()[Access::OFFICER_ASSISTANT];
        $permissions = isset($input['permissions'])
            ? array_values(array_intersect($input['permissions'], $ceiling))
            : $ceiling;

        $row = OfficerAssistant::create([
            'conference_id' => $request->user()->conference_id,
            'assistant_user_id' => $user->id,
            'officer_user_id' => $request->user()->id,
            'permissions' => $permissions,
        ]);
        $this->ensureRole($user, Access::OFFICER_ASSISTANT);
        AuditLogger::record('assistant.add', $row->conference_id, $request->user()->id, 'user', $user->id, ['permissions' => $permissions]);

        return response()->json(['assistant' => ['id' => $row->id, 'user_id' => $user->id, 'permissions' => $permissions]], 201);
    }

    public function revokeAssistant(Request $request, OfficerAssistant $assistant): JsonResponse
    {
        $assistant->delete();
        AuditLogger::record('assistant.revoke', $assistant->conference_id, $request->user()->id, 'user', $assistant->assistant_user_id);

        return response()->json(['ok' => true]);
    }

    // ---- Delegations (delegations.manage) ----

    public function delegations(Request $request): JsonResponse
    {
        $rows = Delegation::query()
            ->with(['user:id,name,email', 'form:id,key,name', 'grantedBy:id,name'])
            ->orderByDesc('created_at')->get()
            ->map(fn (Delegation $d) => [
                'id' => $d->id,
                'user' => ['id' => $d->user_id, 'name' => $d->user?->name, 'email' => $d->user?->email],
                'form' => $d->form ? ['id' => $d->form->id, 'key' => $d->form->key] : null,
                'scope_type' => $d->scope_type, 'scope_id' => $d->scope_id,
                'expires_on' => $d->expires_on?->toDateString(),
                'revoked' => $d->revoked_at !== null,
                'granted_by' => $d->grantedBy?->name,
                'live' => $d->revoked_at === null && ($d->expires_on === null || $d->expires_on->gte(now())),
            ])->values();

        return response()->json(['data' => $rows]);
    }

    public function storeDelegation(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'form_key' => ['nullable', 'string', 'exists:forms,key'],
            'scope_type' => ['required', 'string', 'in:zone,district,conference'],
            'scope_id' => ['nullable', 'integer'],
            'expires_on' => ['nullable', 'date', 'after:today'],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);

        $delegation = Delegation::create([
            'conference_id' => $request->user()->conference_id,
            'user_id' => $user->id,
            'form_id' => isset($input['form_key']) ? Form::where('key', $input['form_key'])->value('id') : null,
            'scope_type' => $input['scope_type'],
            'scope_id' => $input['scope_id'] ?? null,
            'expires_on' => $input['expires_on'] ?? null,
            'granted_by' => $request->user()->id,
        ]);
        $this->ensureRole($user, Access::DELEGATED_USER);
        AuditLogger::record('delegation.create', $delegation->conference_id, $request->user()->id, 'user', $user->id, [
            'form' => $input['form_key'] ?? 'all', 'scope' => $input['scope_type'].':'.($input['scope_id'] ?? 'all'),
            'expires_on' => $delegation->expires_on?->toDateString(),
        ]);

        return response()->json(['delegation' => ['id' => $delegation->id, 'user_id' => $user->id, 'expires_on' => $delegation->expires_on?->toDateString()]], 201);
    }

    public function revokeDelegation(Request $request, Delegation $delegation): JsonResponse
    {
        $delegation->update(['revoked_at' => now()]);
        AuditLogger::record('delegation.revoke', $delegation->conference_id, $request->user()->id, 'user', $delegation->user_id);

        return response()->json(['ok' => true]);
    }

    private function ensureRole(User $user, string $role): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($user->conference_id ?? 0);
        try {
            if (! $user->hasRole($role)) {
                $user->assignRole($role);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }
}
