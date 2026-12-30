<?php

use App\Http\Controllers\Owner\AccountsController;
use App\Http\Controllers\Owner\AlertsController;
use App\Http\Controllers\Owner\AppHealthController;
use App\Http\Controllers\Owner\AuditController;
use App\Http\Controllers\Owner\BackupsController;
use App\Http\Controllers\Owner\HealthController;
use App\Http\Controllers\Owner\IncidentsController;
use App\Http\Controllers\Owner\JobsController;
use App\Http\Controllers\Owner\LogsController;
use App\Http\Controllers\Owner\MaintenanceController;
use App\Http\Controllers\Owner\PlatformController;
use App\Http\Controllers\Owner\RequestsController;
use App\Http\Controllers\Owner\RetentionController;
use App\Http\Controllers\Owner\SecurityController;
use App\Http\Controllers\Owner\SettingsController;
use App\Http\Controllers\Owner\SignInController;
use App\Http\Controllers\Owner\StylesheetController;
use App\Http\Controllers\Owner\UsersController;
use App\Http\Middleware\Owner\EnsureSystemOwner;
use App\Support\Owner\OwnerHost;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
 * Phase 10 (L266): the system owner portal, on its own host only. Required first by web.php, so
 * its `/` comes before the web app's. Nothing is registered when OWNER_PORTAL_HOST is empty, so
 * every portal path answers 404 (on any other host too).
 */
if (! OwnerHost::configured()) {
    return;
}

// Only the GET pages are named (`owner.*`): an unnamed route in a named group would share the
// group's bare prefix as its name, which `route:cache` refuses.
Route::domain(OwnerHost::host())->group(function () {
    // L283.14: no session, no cookie and cacheable for an hour (the gate keeps its Cache-Control).
    Route::get('/owner.css', StylesheetController::class)->name('owner.css')->withoutMiddleware([
        EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class,
    ]);

    Route::get('/sign-in', [SignInController::class, 'show'])->name('owner.sign-in');
    Route::post('/sign-in', [SignInController::class, 'password'])->middleware('throttle:owner-sign-in');
    Route::get('/sign-in/code', [SignInController::class, 'showCode'])->name('owner.sign-in.code');
    Route::post('/sign-in/code', [SignInController::class, 'code'])->middleware('throttle:owner-sign-in');

    Route::middleware(EnsureSystemOwner::class)->group(function () {
        Route::post('/sign-out', [SignInController::class, 'signOut'])->name('owner.sign-out');

        Route::get('/', HealthController::class)->name('owner.health');
        Route::get('/logs', LogsController::class)->name('owner.logs');
        Route::get('/requests', RequestsController::class)->name('owner.requests');
        Route::get('/app-health', AppHealthController::class)->name('owner.app-health');
        Route::get('/app-versions', [AppHealthController::class, 'versions'])->name('owner.app-versions');
        Route::post('/app-versions', [AppHealthController::class, 'saveVersions']);
        Route::get('/audit', AuditController::class)->name('owner.audit');

        Route::get('/security', [SecurityController::class, 'index'])->name('owner.security');
        Route::post('/security/{finding}/review', [SecurityController::class, 'review'])->whereNumber('finding');

        Route::get('/incidents', [IncidentsController::class, 'index'])->name('owner.incidents');
        Route::get('/incidents/new', [IncidentsController::class, 'create'])->name('owner.incidents.new');
        Route::post('/incidents', [IncidentsController::class, 'store']);
        Route::get('/incidents/{incident}', [IncidentsController::class, 'show'])->whereNumber('incident')->name('owner.incidents.show');
        Route::post('/incidents/{incident}/steps/{step}', [IncidentsController::class, 'step'])->whereNumber(['incident', 'step']);
        Route::post('/incidents/{incident}/close', [IncidentsController::class, 'close'])->whereNumber('incident');

        Route::get('/platform', [PlatformController::class, 'index'])->name('owner.platform');
        Route::post('/platform/checks/{service}', [PlatformController::class, 'check'])->whereIn('service', ['mail', 'pdf', 'excel']);

        Route::get('/backups', [BackupsController::class, 'index'])->name('owner.backups');
        Route::get('/backups/{backup}', [BackupsController::class, 'show'])->whereNumber('backup')->name('owner.backups.show');
        Route::post('/backups/{backup}/restore-tests', [BackupsController::class, 'restoreTest'])->whereNumber('backup');
        Route::get('/backups/{backup}/download', [BackupsController::class, 'download'])->whereNumber('backup');

        Route::get('/users', [UsersController::class, 'index'])->name('owner.users');
        Route::get('/users/{user}', [UsersController::class, 'show'])->whereNumber('user')->name('owner.users.show');

        Route::get('/jobs', [JobsController::class, 'index'])->name('owner.jobs');
        Route::get('/jobs/{uuid}/confirm', [JobsController::class, 'confirm'])->where('uuid', '[0-9a-fA-F-]{36}');
        Route::post('/jobs/{uuid}/retry', [JobsController::class, 'retry'])->where('uuid', '[0-9a-fA-F-]{36}');
        Route::post('/jobs/{uuid}/forget', [JobsController::class, 'forget'])->where('uuid', '[0-9a-fA-F-]{36}');

        Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('owner.maintenance');
        Route::get('/maintenance/confirm', [MaintenanceController::class, 'confirm']);
        Route::post('/maintenance', [MaintenanceController::class, 'start']);
        Route::post('/maintenance/off', [MaintenanceController::class, 'end']);

        Route::get('/accounts', [AccountsController::class, 'index'])->name('owner.accounts');
        Route::get('/accounts/new', [AccountsController::class, 'create'])->name('owner.accounts.new');
        Route::post('/accounts', [AccountsController::class, 'store']);
        Route::get('/accounts/{account}', [AccountsController::class, 'show'])->whereNumber('account')->name('owner.accounts.show');
        Route::get('/accounts/{account}/confirm/{action}', [AccountsController::class, 'confirm'])->whereNumber('account')
            ->whereIn('action', AccountsController::ACTIONS);
        Route::post('/accounts/{account}/postings/{posting}/end', [AccountsController::class, 'endPosting'])->whereNumber(['account', 'posting']);
        Route::post('/accounts/{account}/{action}', [AccountsController::class, 'act'])->whereNumber('account')
            ->whereIn('action', AccountsController::ACTIONS);

        Route::get('/settings', [SettingsController::class, 'index'])->name('owner.settings');
        Route::post('/settings', [SettingsController::class, 'save']);

        // L340.4 (D47): the retention of givers' names, confirmed by a system owner behind a confirm page (L340.6).
        Route::get('/retention', [RetentionController::class, 'index'])->name('owner.retention');
        Route::get('/retention/confirm', [RetentionController::class, 'confirm']);
        Route::post('/retention', [RetentionController::class, 'save']);

        Route::get('/alerts', AlertsController::class)->name('owner.alerts');
    });
});
