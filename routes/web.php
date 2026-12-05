<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ScanController;
use App\Http\Controllers\Admin\SiteController;
use App\Http\Controllers\Auth\LoginController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])
        ->middleware('throttle:login')
        ->name('login.attempt');
});

Route::post('/logout', [LoginController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('admin.dashboard');

    Route::get('/scans', [ScanController::class, 'index'])->name('admin.scans.index');
    Route::get('/scans/rows', [ScanController::class, 'rows'])->name('admin.scans.rows');
    Route::get('/scans/{scan}', [ScanController::class, 'show'])->name('admin.scans.show');
    Route::get('/scans/{scan}/report', [ScanController::class, 'report'])->name('admin.scans.report');
    Route::delete('/scans/{scan}', [ScanController::class, 'destroy'])->name('admin.scans.destroy');

    Route::get('/sites', [SiteController::class, 'index'])->name('admin.sites.index');
    Route::get('/sites/create', [SiteController::class, 'create'])->name('admin.sites.create');
    Route::post('/sites', [SiteController::class, 'store'])->name('admin.sites.store');
    Route::get('/sites/{site}', [SiteController::class, 'show'])->name('admin.sites.show');
    Route::get('/sites/{site}/edit', [SiteController::class, 'edit'])->name('admin.sites.edit');
    Route::put('/sites/{site}', [SiteController::class, 'update'])->name('admin.sites.update');
    Route::post('/sites/{site}/scan', [SiteController::class, 'scan'])->name('admin.sites.scan');
    Route::post('/sites/{site}/toggle-pause', [SiteController::class, 'togglePause'])->name('admin.sites.toggle-pause');
    Route::post('/sites/{site}/verify', [SiteController::class, 'verify'])->name('admin.sites.verify');
    Route::delete('/sites/{site}', [SiteController::class, 'destroy'])->name('admin.sites.destroy');
});
