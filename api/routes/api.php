<?php

use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\ChurchController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\DirectoryController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\FormController;
use App\Http\Controllers\Api\V1\MyFormsController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\RegistrationController;
use App\Http\Controllers\Api\V1\SubmissionController;
use Illuminate\Support\Facades\Route;

// Prefix /api/v1 (bootstrap/app.php). Sanctum bearer tokens for web and native alike.

Route::get('directory/registration', [DirectoryController::class, 'registration']);
Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('auth/login', [AuthController::class, 'login']);

Route::middleware(['auth:sanctum', 'conference'])->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/password', [AuthController::class, 'changePassword']);

    Route::middleware('approved')->group(function () {
        Route::middleware('permission:users.approve')->group(function () {
            Route::get('registrations', [RegistrationController::class, 'index']);
            Route::post('registrations/{user}/approve', [RegistrationController::class, 'approve'])->whereNumber('user');
            Route::post('registrations/{user}/reject', [RegistrationController::class, 'reject'])->whereNumber('user');
        });

        Route::get('forms', [FormController::class, 'index']);
        Route::get('forms/{form:key}', [FormController::class, 'show']);
        Route::post('forms/{form:key}/periods/{period}/draft', [SubmissionController::class, 'draft']);
        Route::get('submissions', [SubmissionController::class, 'index']);
        Route::get('submissions/mine', [SubmissionController::class, 'mine']);
        Route::get('submissions/{submission}', [SubmissionController::class, 'show'])->whereNumber('submission');
        Route::get('submissions/{submission}/revisions', [SubmissionController::class, 'revisions'])->whereNumber('submission');
        Route::put('submissions/{submission}', [SubmissionController::class, 'save'])->whereNumber('submission');
        Route::post('submissions/{submission}/preview', [SubmissionController::class, 'preview'])->whereNumber('submission');
        Route::post('submissions/{submission}/submit', [SubmissionController::class, 'submit'])->whereNumber('submission');
        Route::post('submissions/{submission}/return', [SubmissionController::class, 'sendBack'])->whereNumber('submission');
        Route::post('submissions/{submission}/received', [SubmissionController::class, 'received'])
            ->whereNumber('submission')->middleware('permission:reports.mark_received');
        Route::post('submissions/{submission}/attachments', [AttachmentController::class, 'store'])->whereNumber('submission');
        Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->whereNumber('attachment');
        Route::delete('attachments/{attachment}', [AttachmentController::class, 'destroy'])->whereNumber('attachment');

        Route::post('submissions/{submission}/reopen', [SubmissionController::class, 'reopen'])
            ->whereNumber('submission')->middleware('permission:reports.reopen');

        Route::middleware('permission:reports.export')->group(function () {
            Route::get('submissions/export.xlsx', [ExportController::class, 'listXlsx']);
            Route::get('submissions/{submission}/pdf', [ExportController::class, 'pdf'])->whereNumber('submission');
            Route::get('submissions/{submission}/xlsx', [ExportController::class, 'xlsx'])->whereNumber('submission');
            Route::get('forms/womens_ministries_q/periods/{period}/assembled.{format}', [ExportController::class, 'assembledWomens'])
                ->whereNumber('period')->whereIn('format', ['pdf', 'xlsx']);
        });

        Route::get('my/forms', [MyFormsController::class, 'forms']);
        Route::get('dashboard', [DashboardController::class, 'show']);

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->whereNumber('notification');

        Route::post('devices', [DeviceController::class, 'store']);
        Route::delete('devices/{device}', [DeviceController::class, 'destroy'])->whereNumber('device');
        Route::get('push/config', [DeviceController::class, 'config']);

        Route::middleware('permission:backups.manage')->group(function () {
            Route::get('backups', [BackupController::class, 'index']);
            Route::post('backups', [BackupController::class, 'store']);
            Route::get('backups/{backup}/download', [BackupController::class, 'download'])->whereNumber('backup');
        });

        Route::get('churches', [ChurchController::class, 'index']);
        Route::post('churches', [ChurchController::class, 'store']);
        Route::put('churches/{church}', [ChurchController::class, 'update'])->whereNumber('church');
    });
});
