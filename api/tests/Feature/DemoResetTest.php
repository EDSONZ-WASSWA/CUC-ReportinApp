<?php

use App\Models\Conference;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('resets the demo conference without touching CUC data', function () {
    // Snapshot CUC state.
    $cuc = $this->cuc();
    $cucUsersBefore = DB::table('users')->where('conference_id', $cuc->id)->count();
    $cucDistrictsBefore = DB::table('districts')->where('conference_id', $cuc->id)->count();
    $cucRolesBefore = DB::table('roles')->where('conference_id', $cuc->id)->count();

    Artisan::call('demo:reset');

    $demo = Conference::where('slug', 'demo')->firstOrFail();
    expect($demo->is_demo)->toBeTrue()
        ->and(DB::table('zones')->where('conference_id', $demo->id)->count())->toBe(2)
        ->and(DB::table('districts')->where('conference_id', $demo->id)->count())->toBe(4)
        ->and(DB::table('churches')->where('conference_id', $demo->id)->count())->toBe(8)
        ->and(DB::table('users')->where('conference_id', $demo->id)->where('status', 'approved')->count())->toBeGreaterThanOrEqual(9)
        ->and(DB::table('submissions')->where('conference_id', $demo->id)->where('status', 'submitted')->count())->toBeGreaterThanOrEqual(4);

    // CUC untouched.
    expect(DB::table('users')->where('conference_id', $cuc->id)->count())->toBe($cucUsersBefore)
        ->and(DB::table('districts')->where('conference_id', $cuc->id)->count())->toBe($cucDistrictsBefore)
        ->and(DB::table('roles')->where('conference_id', $cuc->id)->count())->toBe($cucRolesBefore);

    // Reset again — idempotent.
    Artisan::call('demo:reset');
    $demo2 = Conference::where('slug', 'demo')->firstOrFail();
    expect(DB::table('districts')->where('conference_id', $demo2->id)->count())->toBe(4);
});
