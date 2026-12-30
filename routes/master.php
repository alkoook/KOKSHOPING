<?php

use App\Http\Controllers\MasterAuthController;
use App\Http\Middleware\EnsureGrandMaster;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');
Route::get('/login', [MasterAuthController::class, 'show'])->middleware('guest')->name('login');
Route::post('/login', [MasterAuthController::class, 'login'])->middleware(['guest', 'throttle:30,1']);
Route::middleware(['auth', 'user.active', EnsureGrandMaster::class])->group(function (): void {
    Route::view('/dashboard', 'master.dashboard')->name('master.dashboard');
    Route::post('/logout', [MasterAuthController::class, 'logout'])->name('logout');
});
