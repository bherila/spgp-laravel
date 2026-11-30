<?php

use App\Http\Controllers\Admin\EmailLogController;
use App\Http\Controllers\Admin\InviteCodeController;
use App\Http\Controllers\Admin\PromoCodeRepositoryController;
use App\Http\Controllers\Admin\SeasonController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PassRequestController;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

// Home page - redirect based on auth status
Route::get('/', function () {
    if (auth()->check()) {
        return redirect('/dashboard');
    }

    return redirect('/login');
});

// Public legal pages
Route::view('/privacy', 'legal.privacy')->name('privacy');
Route::view('/terms', 'legal.terms')->name('terms');

// Auth routes (guest only)
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    // Each form post has its own named limiter (AppServiceProvider), so its buckets are its own.
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:'.AppServiceProvider::LOGIN_LIMITER);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:'.AppServiceProvider::REGISTER_LIMITER);

    // Password reset routes
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->name('password.email')
        ->middleware('throttle:'.AppServiceProvider::FORGOT_PASSWORD_LIMITER);
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update')
        ->middleware('throttle:'.AppServiceProvider::RESET_PASSWORD_LIMITER);
});

// Authenticated View routes
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/pass-requests-view', [DashboardController::class, 'index'])->name('dashboard.pass-requests'); // Alias for consistent naming if needed

    // New pass request page
    Route::get('/request/{season_id}', [PassRequestController::class, 'showRequestForm'])->name('request');

    // Questions (Q&A)
    Route::get('/season/{season_id}/questions', [DashboardController::class, 'index'])->name('questions.index');

    // Admin View routes - protected by 'can:admin' gate
    Route::prefix('admin')->middleware('can:admin')->group(function () {
        Route::get('/invites', [InviteCodeController::class, 'index'])->name('admin.invites');
        Route::get('/seasons', [SeasonController::class, 'index'])->name('admin.seasons');
        Route::get('/seasons/{id}/pass-requests', [SeasonController::class, 'showPassRequests'])->name('admin.seasons.pass-requests');
        Route::get('/seasons/{id}/promo-codes', [PromoCodeRepositoryController::class, 'index'])->name('admin.seasons.promo-codes');
        Route::get('/email-log', [EmailLogController::class, 'index'])->name('admin.email-log');
        Route::get('/users', [UserController::class, 'index'])->name('admin.users');
    });
});
