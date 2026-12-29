<?php

/**
 * One-off: provisions the Playwright smoke users in the testing DB.
 * Run: DB_DATABASE=cuc_v3_testing php artisan tinker provision-e2e.php
 * (Or: php artisan tinker --execute="include 'provision-e2e.php';")
 * Pest's RefreshDatabase wipes these — re-run after a pest run.
 */

use App\Models\User;
use App\Support\Access;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

$mk = function (string $email, string $name, string $password, string $role): User {
    $user = User::query()->firstOrCreate(
        ['email' => $email, 'conference_id' => 1],
        ['name' => $name, 'password' => $password],
    );
    $user->forceFill([
        'name' => $name,
        'password' => $password,
        'status' => 'approved',
        'policy_accepted_at' => $user->policy_accepted_at ?? now(),
    ])->save();
    if (! $user->hasRole($role)) {
        $user->assignRole($role);
    }

    return $user;
};

$registrar = app(PermissionRegistrar::class);
$registrar->setPermissionsTeamId(1);

$pastor = $mk('test.pastor@example.test', 'Test Pastor', 'Pastor-Test1', Access::DISTRICT_PASTOR);
$mk('smoke.officer@example.test', 'Smoke Officer', 'R5b-Smoke1', Access::EXECUTIVE_SECRETARY);
$dept = $mk('smoke.dept@example.test', 'Smoke Dept', 'R5b-Smoke1', Access::DEPARTMENTAL_DIRECTOR);
$zl = $mk('smoke.zl@example.test', 'Smoke ZL', 'R5b-Smoke1', Access::ZONE_LEADER);

DB::table('postings')->updateOrInsert(
    ['user_id' => $pastor->id, 'district_id' => 1, 'position' => 'district_pastor'],
    ['conference_id' => 1, 'status' => 'active', 'starts_on' => '2026-01-01', 'updated_at' => now(), 'created_at' => now()],
);
DB::table('department_users')->updateOrInsert(
    ['user_id' => $dept->id, 'department_id' => 3],
    ['conference_id' => 1, 'role' => 'director', 'updated_at' => now(), 'created_at' => now()],
);
DB::table('zone_leaders')->updateOrInsert(
    ['user_id' => $zl->id, 'zone_id' => 1],
    ['conference_id' => 1, 'starts_on' => '2026-01-01', 'updated_at' => now(), 'created_at' => now()],
);

$registrar->setPermissionsTeamId(null);
echo "provisioned\n";
