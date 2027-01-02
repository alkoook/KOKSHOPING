<?php

use App\Http\Controllers\MasterAuthController;
use App\Http\Controllers\MasterDashboardController;
use App\Http\Middleware\EnsureGrandMaster;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');
Route::get('/login', [MasterAuthController::class, 'show'])->middleware('guest')->name('login');
Route::post('/login', [MasterAuthController::class, 'login'])->middleware(['guest', 'throttle:30,1']);
Route::middleware(['auth', 'user.active', EnsureGrandMaster::class])->group(function (): void {
    Route::get('/dashboard', [MasterDashboardController::class, 'show'])->name('master.dashboard');
    Route::post('/dashboard/refresh', [MasterDashboardController::class, 'refresh'])->middleware('throttle:10,1')->name('master.dashboard.refresh');
    Route::post('/logout', [MasterAuthController::class, 'logout'])->name('logout');
});
