<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DirectoryController;
use App\Http\Controllers\Api\V1\FormController;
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
        Route::get('submissions/mine', [SubmissionController::class, 'mine']);
        Route::get('submissions/{submission}', [SubmissionController::class, 'show'])->whereNumber('submission');
        Route::put('submissions/{submission}', [SubmissionController::class, 'save'])->whereNumber('submission');
        Route::post('submissions/{submission}/submit', [SubmissionController::class, 'submit'])->whereNumber('submission');
    });
});
