<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ScanController;
use App\Http\Controllers\Admin\StoreController;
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
    Route::get('/scans/{scan}', [ScanController::class, 'show'])->name('admin.scans.show');
    Route::delete('/scans/{scan}', [ScanController::class, 'destroy'])->name('admin.scans.destroy');

    Route::get('/stores', [StoreController::class, 'index'])->name('admin.stores.index');
    Route::get('/stores/create', [StoreController::class, 'create'])->name('admin.stores.create');
    Route::post('/stores', [StoreController::class, 'store'])->name('admin.stores.store');
    Route::post('/stores/{store}/scan', [StoreController::class, 'scan'])->name('admin.stores.scan');
    Route::delete('/stores/{store}', [StoreController::class, 'destroy'])->name('admin.stores.destroy');
});
