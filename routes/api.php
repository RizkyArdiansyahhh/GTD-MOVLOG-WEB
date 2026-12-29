<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — REST API for Flutter Application
|--------------------------------------------------------------------------
| All routes here are prefixed with /api
| Version prefix: /api/v1
|
| Authentication: Laravel Sanctum (token-based)
| Authorization : Laravel Policy + Spatie Permission
|
| DO NOT mix web (Inertia) routes here.
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->middleware(\App\Http\Middleware\CheckMinAppVersion::class)->name('api.v1.')->group(function () {

    // ─── Public endpoints (no auth required) ─────────────────────────────
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->name('login');
    });

    // ─── Protected endpoints (Sanctum auth required) ─────────────────────
    Route::middleware('auth:sanctum')->group(function () {

        // Auth
        Route::prefix('auth')->name('auth.')->group(function () {
            Route::post('logout', [AuthController::class, 'logout'])->name('logout');
            Route::get('me', [AuthController::class, 'me'])->name('me');
        });

        // Notifications & Push Devices (Phase 2a Mobile API)
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\NotificationApiController::class, 'index'])->name('index');
            Route::get('unread-count', [\App\Http\Controllers\Api\NotificationApiController::class, 'unreadCount'])->name('unreadCount');
            Route::post('read-all', [\App\Http\Controllers\Api\NotificationApiController::class, 'markAllAsRead'])->name('readAll');
            Route::post('{id}/read', [\App\Http\Controllers\Api\NotificationApiController::class, 'markAsRead'])->name('read');
        });

        Route::prefix('devices')->name('devices.')->group(function () {
            Route::post('/', [\App\Http\Controllers\Api\DeviceApiController::class, 'store'])->name('store');
            Route::delete('/', [\App\Http\Controllers\Api\DeviceApiController::class, 'destroy'])->name('destroy');
        });

        // Users
        Route::apiResource('users', UserController::class)->names('users');

        // Master Data (Priority 1)
        Route::prefix('master')->name('master.')->group(function () {
            Route::get('barges', [\App\Http\Controllers\Api\MasterDataApiController::class, 'barges'])->name('barges');
            Route::get('berths', [\App\Http\Controllers\Api\MasterDataApiController::class, 'berths'])->name('berths');
            Route::get('storage-locations', [\App\Http\Controllers\Api\MasterDataApiController::class, 'storageLocations'])->name('storageLocations');
            Route::get('trucks', [\App\Http\Controllers\Api\MasterDataApiController::class, 'trucks'])->name('trucks');
            Route::get('drivers', [\App\Http\Controllers\Api\MasterDataApiController::class, 'drivers'])->name('drivers');
        });

        // Sessions & Checkpoints (Phase 5D API & Phase 5H Complete)
        Route::get('sessions', [\App\Http\Controllers\Api\SessionApiController::class, 'index'])->name('sessions.index');
        Route::get('sessions/{session}', [\App\Http\Controllers\Api\SessionApiController::class, 'show'])->name('sessions.show');
        Route::get('sessions/{session}/pic-report/export', [\App\Http\Controllers\Api\SessionApiController::class, 'exportPicReport'])->name('sessions.picReport.export');
        Route::get('sessions/{session}/packing-list-items', [\App\Http\Controllers\Api\SessionApiController::class, 'packingListItems'])->name('sessions.packingListItems');
        Route::get('sessions/{session}/allocation-summary', [\App\Http\Controllers\Api\PackingListProgressApiController::class, 'allocationSummary'])->name('sessions.allocationSummary');
        Route::get('sessions/{session}/checkpoints/{checkpoint}/packing-list-progress', [\App\Http\Controllers\Api\PackingListProgressApiController::class, 'progress'])->name('sessions.checkpoints.packingListProgress');
        Route::patch('sessions/{session}/packing-list-items/{item}/measure-type', [\App\Http\Controllers\Api\PackingListProgressApiController::class, 'overrideMeasureType'])->name('sessions.packingListItems.measureType');
        Route::get('sessions/{session}/checkpoints/{checkpoint}/allocation-summary', [\App\Http\Controllers\Api\PackingListProgressApiController::class, 'allocationSummary'])->name('sessions.checkpoints.allocationSummary');
        Route::get('sessions/{session}/checkpoints/{checkpoint}', [\App\Http\Controllers\Api\CheckpointApiController::class, 'show'])->name('sessions.checkpoints.show');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/complete', [\App\Http\Controllers\Api\CheckpointApiController::class, 'complete'])->middleware('idempotent')->name('sessions.checkpoints.complete');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/finance-trigger', [\App\Http\Controllers\Api\CheckpointApiController::class, 'triggerFinance'])->middleware('idempotent')->name('sessions.checkpoints.financeTrigger');

        // Movements (Phase 5E Movement API & Phase 5J.1 Update)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/movements', [\App\Http\Controllers\Api\MovementApiController::class, 'index'])->name('sessions.checkpoints.movements.index');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements', [\App\Http\Controllers\Api\MovementApiController::class, 'store'])->middleware('idempotent')->name('sessions.checkpoints.movements.store');
        Route::match(['put', 'patch'], 'sessions/{session}/movements/{movement}', [\App\Http\Controllers\Api\MovementApiController::class, 'update'])->middleware('idempotent')->name('sessions.movements.update');
        Route::post('sessions/{session}/movements/{movement}/cancel', [\App\Http\Controllers\Api\MovementApiController::class, 'cancel'])->middleware('idempotent')->name('sessions.movements.cancel');
        Route::delete('sessions/{session}/movements/{movement}', [\App\Http\Controllers\Api\MovementApiController::class, 'destroy'])->name('sessions.movements.destroy');

        // General Checkpoint Reports (Scope: CHECKPOINT)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/general-report', [\App\Http\Controllers\Api\ReportApiController::class, 'showGeneral'])->name('sessions.checkpoints.generalReport.show');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/general-report', [\App\Http\Controllers\Api\ReportApiController::class, 'storeGeneral'])->middleware('idempotent')->name('sessions.checkpoints.generalReport.store');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/general-report/complete', [\App\Http\Controllers\Api\ReportApiController::class, 'completeGeneral'])->middleware('idempotent')->name('sessions.checkpoints.generalReport.complete');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/general-report/photos', [\App\Http\Controllers\Api\ReportPhotoApiController::class, 'storeGeneralPhoto'])->middleware('idempotent')->name('sessions.checkpoints.generalReport.photos.store');
        Route::delete('sessions/{session}/checkpoints/{checkpoint}/general-report/photos/{photo}', [\App\Http\Controllers\Api\ReportPhotoApiController::class, 'destroyGeneralPhoto'])->name('sessions.checkpoints.generalReport.photos.destroy');

        // Reports (Phase 5F Report API)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report', [\App\Http\Controllers\Api\ReportApiController::class, 'show'])->name('sessions.checkpoints.movements.report.show');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report', [\App\Http\Controllers\Api\ReportApiController::class, 'store'])->middleware('idempotent')->name('sessions.checkpoints.movements.report.store');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/complete', [\App\Http\Controllers\Api\ReportApiController::class, 'complete'])->middleware('idempotent')->name('sessions.checkpoints.movements.report.complete');

        // Discharge Progress (Consolidated into quantity_logs ledger)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress', [\App\Http\Controllers\Api\ReportApiController::class, 'getDischargeProgress'])->name('sessions.checkpoints.movements.dischargeProgress.index');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress', [\App\Http\Controllers\Api\ReportApiController::class, 'storeDischargeProgress'])->middleware('idempotent')->name('sessions.checkpoints.movements.dischargeProgress.store');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress/{log}/void', [\App\Http\Controllers\Api\ReportApiController::class, 'voidDischargeProgress'])->name('sessions.checkpoints.movements.dischargeProgress.void');

        // Discharge Sessions (Per-Session Unloading Reports for Tongkang Step 1 & Step 2)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'index'])->name('sessions.checkpoints.movements.dischargeSessions.index');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'store'])->middleware('idempotent')->name('sessions.checkpoints.movements.dischargeSessions.store');
        Route::patch('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/items', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'updateItems'])->name('sessions.checkpoints.movements.dischargeSessions.updateItems');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/close', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'close'])->name('sessions.checkpoints.movements.dischargeSessions.close');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/void', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'void'])->name('sessions.checkpoints.movements.dischargeSessions.void');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/finish-bongkar', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'finishBongkar'])->name('sessions.checkpoints.movements.dischargeSessions.finishBongkar');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/reopen-bongkar', [\App\Http\Controllers\Api\DischargeSessionApiController::class, 'reopenBongkar'])->name('sessions.checkpoints.movements.dischargeSessions.reopenBongkar');

        // Report Photos (Phase 5G Photo API)
        Route::post('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/photos', [\App\Http\Controllers\Api\ReportPhotoApiController::class, 'store'])->middleware('idempotent')->name('sessions.checkpoints.movements.report.photos.store');
        Route::delete('sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/photos/{photo}', [\App\Http\Controllers\Api\ReportPhotoApiController::class, 'destroy'])->name('sessions.checkpoints.movements.report.photos.destroy');

        // PBM Trips (Per-Trip Departure/Arrival/Onboard Tracking for Step 1)
        Route::get('sessions/{session}/checkpoints/{checkpoint}/pbm-trips', [\App\Http\Controllers\Api\PbmTripApiController::class, 'index'])->name('sessions.checkpoints.pbmTrips.index');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/pbm-trips', [\App\Http\Controllers\Api\PbmTripApiController::class, 'store'])->middleware('idempotent')->name('sessions.checkpoints.pbmTrips.store');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/pbm-trips/{trip}/milestone', [\App\Http\Controllers\Api\PbmTripApiController::class, 'recordMilestone'])->middleware('idempotent')->name('sessions.checkpoints.pbmTrips.milestone');
        Route::post('sessions/{session}/checkpoints/{checkpoint}/pbm-trips/{trip}/void', [\App\Http\Controllers\Api\PbmTripApiController::class, 'void'])->middleware('idempotent')->name('sessions.checkpoints.pbmTrips.void');
    });

    // ─── Testing-only foundation test probes ──────────────────────────────
    if (app()->environment('testing')) {
        Route::prefix('test-foundation')->group(function () {
            Route::post('business-exception', function () {
                throw new \App\Exceptions\BusinessException('Operasi melanggar aturan bisnis domain.');
            });
            Route::get('forbidden', function () {
                abort(403, 'Akses ditolak untuk peran ini.');
            });
            Route::get('success-envelope', function () {
                return response()->json([
                    'success' => true,
                    'message' => 'Foundation probe success.',
                    'data'    => ['status' => 'operational'],
                ]);
            });
        });
    }
});
