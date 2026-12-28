<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * L241, L256.4: two new permissions, granted in every conference's roles. Frozen constants (no app
 * code); `Access::grants()` carries the same lines, so a new conference's seed gives them too.
 * - `accounts.privileged.manage` (system owners): only they create, reset, deactivate, reactivate
 *   and re-post the officers', IT admins' and system owners' accounts.
 * - `account_changes.view` (the three officers): the Staff page's "Account changes by the IT admin".
 */
return new class extends Migration
{
    private const GRANTS = [
        'accounts.privileged.manage' => ['system_owner'],
        'account_changes.view' => ['president', 'executive_secretary', 'executive_treasurer'],
    ];

    public function up(): void
    {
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
        foreach (array_keys(self::GRANTS) as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            if ($permissionId !== null) {
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
