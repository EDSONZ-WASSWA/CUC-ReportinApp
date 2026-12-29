<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 11 (D2, D51, L303, L309, L310): the church auditor's role in every conference and twelve new
 * permissions, granted as RBAC_MATRIX.md says. Frozen constants (no app code); `Access::grants()`
 * carries the same lines, so a new conference's seed gives them too. No other grant is touched.
 */
return new class extends Migration
{
    private const ROLE = 'church_auditor';

    private const PASTORS = ['district_pastor', 'associate_pastor'];

    private const OFFICERS = ['president', 'executive_secretary', 'executive_treasurer'];

    private const GRANTS = [
        'givers.view' => ['church_treasurer', 'district_pastor', 'associate_pastor', 'president', 'executive_secretary', 'executive_treasurer', 'church_auditor'],
        'givers.manage' => ['church_treasurer'],
        'givers.merge.confirm' => self::PASTORS,
        'givers.rights.log' => ['it_admin'],
        'givers.rights.carry_out' => ['district_pastor', 'associate_pastor', 'president', 'executive_secretary', 'executive_treasurer'],
        'treasury.workspace' => self::OFFICERS,
        'treasury.manage' => ['executive_treasurer'],
        'auditors.assign' => ['it_admin', 'executive_treasurer'],
        'audit.findings.raise' => ['church_auditor', 'executive_treasurer'],
        'audit.findings.answer' => ['church_treasurer'],
        'audit.findings.confirm' => self::PASTORS,
        'audit.periods.mark' => ['church_auditor'],
        // Existing permissions the new role also holds.
        'giving.view' => ['church_auditor'],
        'reports.export' => ['church_auditor'],
    ];

    /** The permissions this migration creates (the last two existed before). */
    private const NEW = [
        'givers.view', 'givers.manage', 'givers.merge.confirm', 'givers.rights.log', 'givers.rights.carry_out',
        'treasury.workspace', 'treasury.manage', 'auditors.assign',
        'audit.findings.raise', 'audit.findings.answer', 'audit.findings.confirm', 'audit.periods.mark',
    ];

    public function up(): void
    {
        foreach (DB::table('conferences')->pluck('id') as $conferenceId) {
            $exists = DB::table('roles')->where('name', self::ROLE)->where('guard_name', 'web')->where('conference_id', $conferenceId)->exists();
            if (! $exists) {
                DB::table('roles')->insert(['name' => self::ROLE, 'guard_name' => 'web', 'conference_id' => $conferenceId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (self::GRANTS as $permission => $roles) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
                $granted = DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
                if (! $granted) {
                    DB::table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                }
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roleIds = DB::table('roles')->where('name', self::ROLE)->pluck('id');
        foreach (['giving.view', 'reports.export'] as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->whereIn('role_id', $roleIds)->delete();
        }
        foreach (self::NEW as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            if ($permissionId !== null) {
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }
        foreach ($roleIds as $roleId) {
            if (! DB::table('model_has_roles')->where('role_id', $roleId)->exists()) {
                DB::table('roles')->where('id', $roleId)->delete();
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
