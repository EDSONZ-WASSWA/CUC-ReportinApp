<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Delegation;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormAudience;
use App\Models\OfficerAssistant;
use App\Models\Posting;
use App\Models\User;
use App\Models\Zone;
use App\Services\Accounts\Confirmations;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\Postings\PostingService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Organisation administration: departments + members, zone leadership history, officer
 * assistants (narrowed permissions JSON), and delegations with expiry.
 */
class OrgAdminController extends Controller
{
    // ---- Departments and offices (departments.manage) ----

    /** Listed until their retirement day (L248.2); `include_retired=1` lists every unit. */
    public function departments(Request $request): JsonResponse
    {
        $request->validate(['include_retired' => ['nullable', 'boolean']]);
        $today = ConferenceClock::today($request->user()->conference_id);
        $departments = self::withMembers(Department::query())
            ->when(! $request->boolean('include_retired'), fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('retired_on')->orWhere('retired_on', '>', $today)))
            ->orderBy('sort')->orderBy('name')->get();

        return response()->json(['data' => $departments->map(fn (Department $d) => self::departmentRow($d))->values()]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $input = $request->validate([
            'key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'name' => ['required', 'string', 'max:200'],
        ]);
        $department = Department::create($input + ['conference_id' => $request->user()->conference_id]);
        AuditLogger::record('department.create', $department->conference_id, $request->user()->id, 'department', $department->id,
            ['before' => null, 'after' => $input]);

        return response()->json(['department' => self::departmentRow(self::reload($department))], 201);
    }

    public function updateDepartment(Request $request, Department $department): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:200']]);
        $before = $department->name;
        $department->update($input);
        if ($before !== $department->name) {
            AuditLogger::record('department.update', $department->conference_id, $request->user()->id, 'department', $department->id,
                ['before' => ['name' => $before], 'after' => ['name' => $department->name]]);
        }

        return response()->json(['department' => self::departmentRow(self::reload($department))]);
    }

    /**
     * L248.2: a department retires on a date, from which it takes no new posting and leaves the
     * pickers; past records keep it. Not while it has members or a readable form it owns or
     * receives (L256.16), and never an office.
     */
    public function retireDepartment(Request $request, Department $department): JsonResponse
    {
        $today = ConferenceClock::today($department->conference_id);
        $input = $request->validate(['on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today]]);
        $on = $input['on'] ?? $today;
        if ($department->isOffice()) {
            throw AppException::invalid('office_not_retirable');
        }

        DB::transaction(function () use ($department, $today, $on, $request) {
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            if ($department->isRetiredOn($today)) {
                throw AppException::invalid('already_retired');
            }
            $members = Posting::query()->where('post_type', Posting::TYPE_UNIT)->where('department_id', $department->id)
                ->whereIn('status', ['active', 'pending'])
                ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->count();
            $forms = Form::query()->readable()
                ->where(fn (Builder $q) => $q->where('department_id', $department->id)->orWhereIn('id', FormAudience::query()
                    ->select('form_id')->where('relation', FormAudience::RECIPIENT)->where('department_id', $department->id)))
                ->orderBy('key')->pluck('key')->all();
            if ($members > 0 || $forms !== []) {
                throw AppException::conflict('department_in_use', ['members' => $members, 'forms' => $forms]);
            }
            $before = $department->retired_on?->toDateString();
            $department->forceFill(['retired_on' => $on])->save();
            AuditLogger::record('department.retire', $department->conference_id, $request->user()->id, 'department', $department->id,
                ['before' => ['retired_on' => $before], 'after' => ['retired_on' => $on]]);
        });

        return response()->json(['department' => self::departmentRow(self::reload($department))]);
    }

    public function restoreDepartment(Request $request, Department $department): JsonResponse
    {
        if ($department->retired_on === null) {
            throw AppException::invalid('not_retired');
        }
        $before = $department->retired_on->toDateString();
        $department->forceFill(['retired_on' => null])->save();
        AuditLogger::record('department.restore', $department->conference_id, $request->user()->id, 'department', $department->id,
            ['before' => ['retired_on' => $before], 'after' => ['retired_on' => null]]);

        return response()->json(['department' => self::departmentRow(self::reload($department))]);
    }

    /** The unit's changes, newest first (L248.2). Entries from before phase 9 recorded only what they set. */
    public function departmentHistory(Request $request, Department $department): JsonResponse
    {
        // L260.3: the audit log has no global scope; the conference is named.
        $entries = AuditLog::query()->where('conference_id', $department->conference_id)
            ->where('subject_type', 'department')->where('subject_id', (string) $department->id)
            ->whereIn('action', ['department.create', 'department.update', 'department.retire', 'department.restore'])
            ->with('user:id,name')->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $entries->map(function (AuditLog $a) {
            $meta = (array) $a->meta;
            $paired = array_key_exists('before', $meta) || array_key_exists('after', $meta);
            $set = array_diff_key($meta, array_flip(['via', 'operator']));

            return [
                'id' => $a->id,
                'action' => $a->action,
                'at' => $a->created_at?->toIso8601String(),
                'by' => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name] : null,
                'before' => $paired ? ($meta['before'] ?? null) : null,
                'after' => $paired ? ($meta['after'] ?? null) : ($set === [] ? null : $set),
            ];
        })->values()]);
    }

    /** @return array{id: int, key: string, name: string, kind: string, sort: int, members: int, retired_on: ?string} */
    private static function departmentRow(Department $d): array
    {
        return [
            'id' => $d->id, 'key' => $d->key, 'name' => $d->name, 'kind' => $d->kind, 'sort' => (int) $d->sort,
            'members' => (int) ($d->members_count ?? 0), 'retired_on' => $d->retired_on?->toDateString(),
        ];
    }

    /** @param  Builder<Department>  $query */
    private static function withMembers(Builder $query): Builder
    {
        return $query->withCount(['postings as members_count' => fn ($q) => $q->current()->where('post_type', Posting::TYPE_UNIT)]);
    }

    private static function reload(Department $department): Department
    {
        return self::withMembers(Department::query())->findOrFail($department->id);
    }

    /** Members are the unit's current postings (D40); the old department_users rows are frozen. */
    public function departmentMembers(Request $request, Department $department): JsonResponse
    {
        $members = $department->postings()->current()->where('post_type', Posting::TYPE_UNIT)
            ->with('user:id,name,email,phone,status')->get()
            ->map(fn (Posting $p) => [
                'id' => $p->id, 'user_id' => $p->user_id, 'name' => $p->user?->name,
                'email' => $p->user?->email, 'status' => $p->user?->status, 'role' => $p->position,
                'starts_on' => $p->starts_on?->toDateString(), 'ends_on' => $p->ends_on?->toDateString(),
            ])->values();

        return response()->json(['data' => $members]);
    }

    public function addDepartmentMember(Request $request, Department $department): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['nullable', 'string', 'in:director,member,holder'],
            'starts_on' => ['nullable', 'date'],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);

        $exists = $department->postings()->current()->where('post_type', Posting::TYPE_UNIT)->where('user_id', $user->id)->exists();
        if (! $exists) {
            PostingService::open([
                'conference_id' => $request->user()->conference_id, 'user_id' => $user->id,
                'post_type' => Posting::TYPE_UNIT, 'department_id' => $department->id,
                'position' => $input['role'] ?? ($department->isOffice() ? 'holder' : 'director'),
                'starts_on' => $input['starts_on'] ?? null,
            ], $request->user(), $request->boolean('acknowledge_warnings', true));
        }
        AuditLogger::record('department.member_add', $department->conference_id, $request->user()->id, 'department', $department->id, ['user_id' => $user->id]);

        return response()->json(['ok' => true], 201);
    }

    public function removeDepartmentMember(Request $request, Department $department, User $user): JsonResponse
    {
        $department->postings()->current()->where('post_type', Posting::TYPE_UNIT)->where('user_id', $user->id)->get()
            ->each(fn (Posting $p) => PostingService::end($p, null, $request->user(), 'removed'));
        AuditLogger::record('department.member_remove', $department->conference_id, $request->user()->id, 'department', $department->id, ['user_id' => $user->id]);

        return response()->json(['ok' => true]);
    }

    // ---- Zone leaders (wrappers over zone postings, postings.manage) ----

    public function zoneLeaders(Request $request): JsonResponse
    {
        $leaders = Posting::query()->where('post_type', Posting::TYPE_ZONE)
            ->with(['zone:id,code,name,type', 'user:id,name,email'])->orderByDesc('starts_on')->get()
            ->map(fn (Posting $l) => [
                'id' => $l->id, 'zone' => ['id' => $l->zone_id, 'name' => $l->zone?->name, 'code' => $l->zone?->code, 'type' => $l->zone?->type],
                'user' => ['id' => $l->user_id, 'name' => $l->user?->name, 'email' => $l->user?->email],
                'starts_on' => $l->starts_on?->toDateString(), 'ends_on' => $l->ends_on?->toDateString(), 'status' => $l->status,
            ])->values();

        return response()->json(['data' => $leaders]);
    }

    /**
     * Opens a zone posting. The current leader is no longer ended silently (D31): a second holder
     * is a warning the caller acknowledges, and the old posting is ended on its own.
     */
    public function assignZoneLeader(Request $request): JsonResponse
    {
        $input = $request->validate([
            'zone_id' => ['required', 'integer', 'exists:zones,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'starts_on' => ['nullable', 'date'],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);
        $zone = Zone::findOrFail($input['zone_id']);
        $ack = $request->boolean('acknowledge_warnings');

        $pastorInZone = $user->postings()->activePastorate()
            ->whereHas('district', fn ($d) => $d->where('zone_id', $zone->id))->exists();
        if (! $pastorInZone && ! empty($input['district_id'])) {
            $inZone = District::query()->whereKey((int) $input['district_id'])->where('zone_id', $zone->id)->exists();
            if (! $inZone) {
                throw AppException::invalid('district_not_in_zone', 'district_id');
            }
        }

        $leader = DB::transaction(function () use ($input, $user, $zone, $request, $pastorInZone, $ack) {
            if (! $pastorInZone && ! empty($input['district_id'])) {
                PostingService::open([
                    'conference_id' => $request->user()->conference_id, 'user_id' => $user->id,
                    'post_type' => Posting::TYPE_DISTRICT, 'district_id' => (int) $input['district_id'],
                    'position' => Posting::DISTRICT_PASTOR, 'starts_on' => $input['starts_on'] ?? null,
                ], $request->user(), $ack);
            }

            return PostingService::open([
                'conference_id' => $request->user()->conference_id, 'user_id' => $user->id,
                'post_type' => Posting::TYPE_ZONE, 'zone_id' => $zone->id,
                'position' => Posting::ZONE_LEADER, 'starts_on' => $input['starts_on'] ?? null,
            ], $request->user(), $ack);
        });
        AuditLogger::record('zone_leader.assign', $request->user()->conference_id, $request->user()->id, 'zone', $zone->id, ['user_id' => $user->id]);

        return response()->json(['leader' => [
            'id' => $leader->id, 'zone_id' => $leader->zone_id, 'user_id' => $leader->user_id,
            'starts_on' => $leader->starts_on?->toDateString(),
        ], 'warnings' => $leader->warnings], 201);
    }

    public function endZoneLeader(Request $request, Posting $posting): JsonResponse
    {
        abort_unless($posting->post_type === Posting::TYPE_ZONE, 404);
        $input = $request->validate(['ends_on' => ['nullable', 'date']]);
        $posting = PostingService::end($posting, $input['ends_on'] ?? null, $request->user());
        AuditLogger::record('zone_leader.end', $posting->conference_id, $request->user()->id, 'zone', $posting->zone_id, ['user_id' => $posting->user_id]);

        return response()->json(['ok' => true, 'warnings' => $posting->warnings]);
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
                // L265.2: pending until the officer confirms.
                'confirmation' => $a->confirmation,
                'lapses_at' => $a->lapses_at?->toIso8601String(),
                'decided_at' => $a->decided_at?->toIso8601String(),
            ])->values();

        return response()->json(['data' => $rows]);
    }

    public function storeAssistant(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'officer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'in:'.implode(',', Access::PERMISSIONS)],
        ]);
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $request->user()->conference_id, 404);
        // The IT admin sets assistants up on an officer's behalf (D19); the officer is named, and
        // confirms the seat before it grants anything (L265.2).
        $officer = User::findOrFail($input['officer_user_id'] ?? $request->user()->id);
        abort_unless($officer->conference_id === $request->user()->conference_id && $officer->isApproved() && $officer->hasAnyRole(Access::OFFICERS), 422, 'officer_user_id must be an officer.');
        // The assistant role reads every report: never the caller, never the officer, never an
        // administrator account (D19, D62: the IT admin opens content only through an intervention).
        if ($user->id === $request->user()->id || $user->id === $officer->id) {
            throw AppException::invalid('assistant_self', 'user_id');
        }
        if ($user->holdsAdminRole()) {
            throw AppException::invalid('it_admin_role_conflict', 'user_id');
        }
        if (! $user->isApproved()) {
            throw AppException::invalid('user_not_approved', 'user_id');
        }

        // The role grant is the ceiling — a JSON entry outside it is meaningless.
        $ceiling = Access::grants()[Access::OFFICER_ASSISTANT];
        $permissions = isset($input['permissions'])
            ? array_values(array_intersect($input['permissions'], $ceiling))
            : $ceiling;

        // L265.2: pending, no role and no seat until the officer confirms; it lapses after 7 days.
        $row = OfficerAssistant::create([
            'conference_id' => $request->user()->conference_id,
            'assistant_user_id' => $user->id,
            'officer_user_id' => $officer->id,
            'permissions' => $permissions,
            'confirmation' => OfficerAssistant::PENDING,
            'prepared_by' => $request->user()->id,
            'lapses_at' => Confirmations::lapsesAt(),
        ]);
        NotificationService::notify([$officer->id], $row->conference_id, 'assistant_seat_requested', ['name' => $user->name], ['assistant_seat_id' => $row->id]);
        AuditLogger::record('assistant.add', $row->conference_id, $request->user()->id, 'user', $user->id, [
            'permissions' => $permissions, 'officer_user_id' => $officer->id, 'confirmation' => OfficerAssistant::PENDING, 'notified' => [$officer->id],
        ]);

        return response()->json(['assistant' => [
            'id' => $row->id, 'user_id' => $user->id, 'permissions' => $permissions,
            'confirmation' => OfficerAssistant::PENDING, 'lapses_at' => $row->lapses_at?->toIso8601String(),
        ]], 201);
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
            ->with(['user:id,name,email', 'form:id,key,name', 'grantedBy:id,name', 'requestedBy:id,name'])
            ->orderByDesc('created_at')->get()
            ->map(fn (Delegation $d) => [
                'id' => $d->id,
                'user' => ['id' => $d->user_id, 'name' => $d->user?->name, 'email' => $d->user?->email],
                'form' => $d->form ? ['id' => $d->form->id, 'key' => $d->form->key] : null,
                'scope_type' => $d->scope_type, 'scope_id' => $d->scope_id,
                'expires_on' => $d->expires_on?->toDateString(),
                'revoked' => $d->revoked_at !== null,
                'granted_by' => $d->grantedBy?->name,
                'requested_by' => $d->requestedBy ? ['id' => $d->requestedBy->id, 'name' => $d->requestedBy->name] : null,
                // L265.2: live only once the officer who asked has confirmed it.
                'confirmation' => $d->confirmation,
                'lapses_at' => $d->lapses_at?->toIso8601String(),
                'decided_at' => $d->decided_at?->toIso8601String(),
                'live' => $d->confirmation === Delegation::CONFIRMED && $d->revoked_at === null && ($d->expires_on === null || $d->expires_on->gte(now())),
            ])->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * D67: a time-limited right to fill one district's reports while its pastor is away. The IT admin
     * prepares it when an officer asks; it names who asked, who is granted, the district and the end
     * date. Never to the caller or to an administrator account (D19, D62). L265.2: it is pending and
     * grants nothing until the officer who asked confirms it; it lapses after 7 days.
     */
    public function storeDelegation(Request $request): JsonResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'requested_by' => ['required', 'integer', 'exists:users,id'],
            'form_key' => ['nullable', 'string', 'max:64'],
            'scope_type' => ['required', 'string', 'in:district'],
            'scope_id' => ['required', 'integer'],
            'expires_on' => ['required', 'date', 'after:today'],
        ]);
        $caller = $request->user();
        $user = User::findOrFail($input['user_id']);
        abort_unless($user->conference_id === $caller->conference_id, 404);
        if ($user->id === $caller->id) {
            throw AppException::invalid('delegation_to_self', 'user_id');
        }
        if ($user->holdsAdminRole()) {
            throw AppException::invalid('it_admin_role_conflict', 'user_id');
        }
        if (! $user->isApproved()) {
            throw AppException::invalid('user_not_approved', 'user_id');
        }
        $officer = User::query()->where('conference_id', $caller->conference_id)->find($input['requested_by']);
        if (! $officer || ! $officer->hasAnyRole(Access::OFFICERS)) {
            throw AppException::invalid('requested_by_not_officer', 'requested_by');
        }
        // The officer who asked answers for the grant (D67): a pending, rejected or deactivated
        // account cannot be named.
        if (! $officer->isApproved()) {
            throw AppException::invalid('requested_by_not_active', 'requested_by');
        }
        $district = District::query()->find($input['scope_id']) ?? throw AppException::invalid('district_required', 'scope_id');
        $formId = null;
        if (isset($input['form_key'])) {
            $formId = Form::query()->where('key', $input['form_key'])->value('id') ?? throw AppException::invalid('unknown_form', 'form_key');
        }

        $delegation = Delegation::create([
            'conference_id' => $caller->conference_id,
            'user_id' => $user->id,
            'form_id' => $formId,
            'scope_type' => 'district',
            'scope_id' => $district->id,
            'expires_on' => $input['expires_on'],
            'granted_by' => $caller->id,
            'requested_by' => $officer->id,
            'confirmation' => Delegation::PENDING,
            'lapses_at' => Confirmations::lapsesAt(),
        ]);
        // D67 accountability, L265.2: the officer who asked is told, in-app, and confirms or declines
        // it; the audit entry records that they were told.
        NotificationService::notify([$officer->id], $delegation->conference_id, 'delegation_requested', [
            'name' => $user->name, 'district' => $district->name,
            'form' => $formId ? (string) Form::query()->find($formId)?->displayName() : __('cuc.delegation.all_forms'),
            'until' => $delegation->expires_on?->toDateString(),
        ], ['delegation_id' => $delegation->id]);
        AuditLogger::record('delegation.create', $delegation->conference_id, $caller->id, 'user', $user->id, [
            'form' => $input['form_key'] ?? 'all', 'scope' => 'district:'.$district->id,
            'expires_on' => $delegation->expires_on?->toDateString(), 'requested_by' => $officer->id,
            'notified' => [$officer->id], 'confirmation' => Delegation::PENDING,
        ]);

        return response()->json(['delegation' => [
            'id' => $delegation->id, 'user_id' => $user->id, 'requested_by' => $officer->id,
            'scope_type' => 'district', 'scope_id' => $district->id, 'expires_on' => $delegation->expires_on?->toDateString(),
            'confirmation' => Delegation::PENDING, 'lapses_at' => $delegation->lapses_at?->toIso8601String(),
        ]], 201);
    }

    public function revokeDelegation(Request $request, Delegation $delegation): JsonResponse
    {
        $delegation->update(['revoked_at' => now()]);
        AuditLogger::record('delegation.revoke', $delegation->conference_id, $request->user()->id, 'user', $delegation->user_id);

        return response()->json(['ok' => true]);
    }
}
