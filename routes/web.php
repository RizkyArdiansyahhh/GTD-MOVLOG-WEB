<?php

declare(strict_types=1);
use App\Http\Controllers\Web\Auth\AccountActivationController;
use App\Http\Controllers\Web\Auth\PasswordResetController;
use App\Http\Controllers\Web\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Web\Customer\NotificationController as CustomerNotificationController;
use App\Http\Controllers\Web\Customer\ProfileController as CustomerProfileController;
use App\Http\Controllers\Web\CustomerDashboardController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\GlobalSearchController;
use App\Http\Controllers\Web\Internal\NotificationController as InternalNotificationController;
use App\Http\Controllers\Web\KelolaAkunController;
use App\Http\Controllers\Web\LaporanController;
use App\Http\Controllers\Web\MasterArmadaController;
use App\Http\Controllers\Web\MonitoringBarangController;
use App\Http\Controllers\Web\MonitoringCheckpointController;
use App\Http\Controllers\Web\ProfileController;
use App\Http\Controllers\Web\ReportTemplateController;
use App\Http\Controllers\Web\SesiPekerjaController;
use App\Http\Controllers\Web\SubmitBerkasController;
use App\Http\Controllers\Web\SupportController;
use App\Http\Controllers\Web\UserController;
use App\Http\Controllers\Web\VerifikasiBerkasController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Web Routes — Logistics Management System (Inertia.js + React + TS)
|--------------------------------------------------------------------------
*/

// Landing Page
Route::get('/welcome', fn () => view('welcome'))->name('welcome');

// ============================
// Guest Routes
// ============================
Route::middleware('guest')->group(function () {
    Route::get('login', fn () => Inertia::render('Auth/Login'))
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->name('login.store');

    Route::get('forgot-password', [PasswordResetController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    Route::get('reset-password/{token}', [PasswordResetController::class, 'edit'])
        ->name('password.reset');

    Route::post('reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('password.update');
});

// Account Activation (Token-gated single-use links sent to company email)
Route::get('activate-account/{token}', [AccountActivationController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('activation.show');

Route::post('activate-account', [AccountActivationController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('activation.store');



// Support & System Guide Routes (Public & Authenticated)
Route::get('/pusat-bantuan', [SupportController::class, 'helpCenter'])
    ->name('pusat-bantuan');
Route::get('/panduan', [SupportController::class, 'systemGuide'])
    ->name('panduan');

// English Aliases for Support & Guides
Route::get('/help-center', [SupportController::class, 'helpCenter'])
    ->name('help-center');
Route::get('/system-guide', [SupportController::class, 'systemGuide'])
    ->name('system-guide');

// ============================
// Authenticated Routes
// ============================
Route::middleware(['auth', 'verified'])->group(function () {

    // Dashboard (Admin / Staff / Supervisor / Customer Redirect)
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/dashboard', fn () => redirect()->route('dashboard'));

    // Internal Notifications (bell in Navbar — non-customer authenticated users)
    Route::get('notifications', [InternalNotificationController::class, 'index'])
        ->name('notifications.index');
    Route::post('notifications/{id}/read', [InternalNotificationController::class, 'markAsRead'])
        ->name('notifications.read');
    Route::post('notifications/read-all', [InternalNotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');

    // Global Search Endpoints
    Route::get('global-search/quick', [GlobalSearchController::class, 'quick'])
        ->name('global-search.quick');
    Route::get('search', [GlobalSearchController::class, 'index'])
        ->name('global-search.index');

    // Internal Profile Management (Staff, Supervisor, Super Admin, Field Worker)
    Route::get('/profil', [ProfileController::class, 'edit'])
        ->name('profile.edit');
    Route::post('/profil', [ProfileController::class, 'update'])
        ->name('profile.update');
    Route::put('/profil/password', [ProfileController::class, 'updatePassword'])
        ->name('profile.password.update');
    Route::get('/profile', fn () => redirect()->route('profile.edit'));

    // --- Super Admin Routes --------------------------------------------
    Route::middleware('role:super-admin')->group(function () {
        // Kelola Akun
        Route::get('kelola-akun', [KelolaAkunController::class, 'index'])
            ->name('kelola-akun');
        Route::get('kelola-akun/companies', [KelolaAkunController::class, 'getCompanies'])
            ->name('kelola-akun.companies');
        Route::get('kelola-akun/tambah', [KelolaAkunController::class, 'create'])
            ->name('kelola-akun.create');
        Route::post('kelola-akun/tambah', [KelolaAkunController::class, 'store'])
            ->name('kelola-akun.store');
        Route::patch('kelola-akun/{user}/status', [KelolaAkunController::class, 'toggleStatus'])
            ->name('kelola-akun.toggle-status');

        // Master Template Laporan (Read-Only SOP Catalog — locked to preserve mobile & historical integrity)
        Route::get('template-laporan', [ReportTemplateController::class, 'index'])
            ->name('template-laporan.index');
    });

    // --- Kelola Sesi Pekerja (Super Admin & Staff) --------------------
    Route::middleware('role:super-admin|staff')->group(function () {
        Route::get('sesi-pekerja', [SesiPekerjaController::class, 'index'])
            ->name('sesi-pekerja');

        // Aliases for kelola-sesi
        Route::get('kelola-sesi', [SesiPekerjaController::class, 'index'])
            ->name('kelola-sesi');

        // Master Armada (Tongkang & Truk)
        Route::get('master-armada', [MasterArmadaController::class, 'index'])
            ->name('master-armada.index');
        Route::post('master-armada/barges', [MasterArmadaController::class, 'storeBarge'])
            ->name('master-armada.barges.store');
        Route::put('master-armada/barges/{barge}', [MasterArmadaController::class, 'updateBarge'])
            ->name('master-armada.barges.update');
        Route::patch('master-armada/barges/{barge}/status', [MasterArmadaController::class, 'toggleBargeStatus'])
            ->name('master-armada.barges.toggle-status');
        Route::post('master-armada/trucks', [MasterArmadaController::class, 'storeTruck'])
            ->name('master-armada.trucks.store');
        Route::put('master-armada/trucks/{truck}', [MasterArmadaController::class, 'updateTruck'])
            ->name('master-armada.trucks.update');
        Route::patch('master-armada/trucks/{truck}/status', [MasterArmadaController::class, 'toggleTruckStatus'])
            ->name('master-armada.trucks.toggle-status');
    });

    // --- Supervisor Routes --------------------------------------------
    Route::middleware('role:supervisor')->group(function () {
        // Verifikasi Berkas
        Route::get('verifikasi-berkas', [VerifikasiBerkasController::class, 'index'])
            ->name('verifikasi-berkas');
        Route::get('verifikasi-berkas/{contractNumber}', [VerifikasiBerkasController::class, 'show'])
            ->name('verifikasi-berkas.show');
        Route::post('verifikasi-berkas/{document}/verify', [VerifikasiBerkasController::class, 'verify'])
            ->name('verifikasi-berkas.verify');
        Route::post('verifikasi-berkas/{document}/reject', [VerifikasiBerkasController::class, 'reject'])
            ->name('verifikasi-berkas.reject');
        Route::get('verifikasi-berkas/file/{document}', [VerifikasiBerkasController::class, 'serveFile'])
            ->name('verifikasi-berkas.file');
    });

    // User Management
    Route::resource('users', UserController::class);

    // Sesi Pekerja Operations
    Route::get('sesi-pekerja/{session}', [SesiPekerjaController::class, 'show'])
        ->name('sesi-pekerja.show');

    Route::get('kelola-sesi/{session}', [SesiPekerjaController::class, 'show'])
        ->name('kelola-sesi.show');

    Route::post('sesi-pekerja/{session}/assign-all', [SesiPekerjaController::class, 'assignAllStages'])
        ->name('sesi-pekerja.assign-all');

    Route::post('sesi-pekerja/{session}/stages/{stage}/assign', [SesiPekerjaController::class, 'assignStage'])
        ->name('sesi-pekerja.stages.assign');

    Route::post('sesi-pekerja/{session}/stages/{stage}/complete', [SesiPekerjaController::class, 'completeStage'])
        ->name('sesi-pekerja.stages.complete');

    // Movement & Report Operations for Web Admin
    Route::post('sesi-pekerja/{session}/stages/{stage}/movements', [SesiPekerjaController::class, 'storeMovement'])
        ->name('sesi-pekerja.stages.movements.store');

    Route::delete('sesi-pekerja/{session}/movements/{movement}', [SesiPekerjaController::class, 'deleteMovement'])
        ->name('sesi-pekerja.movements.destroy');

    Route::patch('sesi-pekerja/{session}/movements/{movement}/allocation', [SesiPekerjaController::class, 'updateMovementAllocation'])
        ->name('sesi-pekerja.movements.allocation.update');

    Route::post('sesi-pekerja/{session}/stages/{stage}/movements/{movement}/reports', [SesiPekerjaController::class, 'saveReport'])
        ->name('sesi-pekerja.stages.movements.reports.save');

    Route::post('sesi-pekerja/{session}/stages/{stage}/movements/{movement}/complete-report', [SesiPekerjaController::class, 'completeReport'])
        ->name('sesi-pekerja.stages.movements.reports.complete');

    Route::post('sesi-pekerja/{session}/stages/{stage}/movements/{movement}/discharge-progress', [SesiPekerjaController::class, 'storeDischargeProgress'])
        ->name('sesi-pekerja.stages.movements.discharge-progress.store');

    // Master Data JSON endpoints for Web UI dropdowns
    Route::prefix('master')->name('web.master.')->group(function () {
        Route::get('barges', [\App\Http\Controllers\Api\MasterDataApiController::class, 'barges'])->name('barges');
        Route::get('berths', [\App\Http\Controllers\Api\MasterDataApiController::class, 'berths'])->name('berths');
        Route::get('storage-locations', [\App\Http\Controllers\Api\MasterDataApiController::class, 'storageLocations'])->name('storageLocations');
        Route::get('trucks', [\App\Http\Controllers\Api\MasterDataApiController::class, 'trucks'])->name('trucks');
        Route::get('drivers', [\App\Http\Controllers\Api\MasterDataApiController::class, 'drivers'])->name('drivers');
    });

    // --- Internal Operational Routes (Super Admin, Staff, Supervisor) ---
    Route::middleware('role:super-admin|staff|supervisor')->group(function () {
        // Monitoring Barang
        Route::get('monitoring-barang', [MonitoringBarangController::class, 'index'])
            ->name('monitoring-barang.index');

        // Monitoring Checkpoint
        Route::prefix('monitoring-checkpoint')->group(function () {
            Route::get('/', [MonitoringCheckpointController::class, 'index'])
                ->name('monitoring-checkpoint.index');

            Route::get('/{assignmentNo}', [MonitoringCheckpointController::class, 'show'])
                ->name('monitoring-checkpoint.show');
        });

        // Submit Berkas
        Route::prefix('submit-berkas')
            ->name('submit-berkas.')
            ->controller(SubmitBerkasController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/customers', 'storeCustomer')->name('customers.store');
                Route::post('/start', 'startAssignment')->name('start');
                Route::post('/step', 'saveStep')->name('save-step');
                Route::get('/{assignmentNoRef}', 'show')->name('show');
                Route::post('/{assignmentNoRef}/finalize', 'finalize')->name('finalize');
                Route::get('{assignmentNoRef}/status', 'status')->name('status');
            });
        Route::get('submit-document', fn () => redirect()->route('submit-berkas.index'));

        // Laporan & Reports
        Route::get('laporan', [LaporanController::class, 'index'])
            ->name('laporan.index');
        Route::get('laporan/export', [LaporanController::class, 'export'])
            ->name('laporan.export');
        Route::get('laporan/history', [LaporanController::class, 'history'])
            ->name('laporan.history');
        Route::get('laporan/history/{reportExport}/download', [LaporanController::class, 'downloadHistory'])
            ->name('laporan.history.download');
        Route::get('reports', [LaporanController::class, 'index'])
            ->name('reports.index');
        Route::get('report', [LaporanController::class, 'index'])
            ->name('report.index');

        Route::get('checkpoint-monitoring', fn () => redirect()->route('monitoring-checkpoint.index'));
        Route::get('shipments', fn () => redirect()->route('monitoring-barang.index'));
    });

    Route::get('drivers', fn () => redirect()->route('kelola-akun'));

    // Logout
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});

// ============================
// Customer Portal Routes
// ============================
Route::middleware(['auth', 'verified', 'role:customer'])->prefix('customer')->name('customer.')->group(function () {

    Route::get('/', [CustomerDashboardController::class, 'index'])
        ->name('index');

    Route::get('/dashboard', [CustomerDashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/monitoring-barang', [CustomerDashboardController::class, 'monitoring'])
        ->name('monitoring');

    Route::get('/monitoring-barang/{id}', [CustomerDashboardController::class, 'detail'])
        ->name('monitoring.detail');

    Route::get('/checkpoints', [CustomerDashboardController::class, 'checkpoints'])
        ->name('checkpoints');

    Route::get('/shipment/{id}', [CustomerDashboardController::class, 'detail'])
        ->name('shipment.detail');

    Route::get('/shipment/{session}/photos/{photo}', [CustomerDashboardController::class, 'servePhoto'])
        ->name('shipment.photo');

    // Customer Profile Management
    Route::get('/profil', [CustomerProfileController::class, 'edit'])
        ->name('profile.edit');
    Route::post('/profil', [CustomerProfileController::class, 'update'])
        ->name('profile.update');
    Route::put('/profil/password', [CustomerProfileController::class, 'updatePassword'])
        ->name('profile.password.update');
    Route::get('/profile', fn () => redirect()->route('customer.profile.edit'));

    // Customer Notifications
    Route::get('/notifications', [CustomerNotificationController::class, 'index'])
        ->name('notifications.index');
    Route::post('/notifications/{id}/read', [CustomerNotificationController::class, 'markAsRead'])
        ->name('notifications.read');
    Route::post('/notifications/read-all', [CustomerNotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');

    // Customer Support & System Guide
    Route::get('/pusat-bantuan', [SupportController::class, 'helpCenter'])
        ->name('pusat-bantuan');
    Route::get('/panduan', [SupportController::class, 'systemGuide'])
        ->name('panduan');
    Route::get('/help-center', [SupportController::class, 'helpCenter'])
        ->name('help-center');
    Route::get('/system-guide', [SupportController::class, 'systemGuide'])
        ->name('system-guide');
});
