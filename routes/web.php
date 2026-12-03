<?php

use App\Http\Controllers\Admin\EmailLogController;
use App\Http\Controllers\Admin\InviteCodeController;
use App\Http\Controllers\Admin\PromoCodeRepositoryController;
use App\Http\Controllers\Admin\SeasonController;
use App\Http\Controllers\AgreementController;
use App\Http\Controllers\Auth\ProviderLoginController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PassRequestController;
use App\Providers\AppServiceProvider;
use App\Support\IdentityProvider;
use Illuminate\Support\Facades\Route;

// Home page - redirect based on auth status
Route::get('/', function () {
    if (auth()->check()) {
        return redirect('/dashboard');
    }

    return redirect('/login');
});

// Registration stays here while season codes do: the invite code and the agreement are this
// application's admission rules. It also creates the person's identity at the provider
// (App\Services\Auth\ProviderRegistration). Once season codes live at the provider it sends
// people to the provider's code page instead (docs/season-codes.md).
Route::middleware('guest')->group(function () {
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:'.AppServiceProvider::REGISTER_LIMITER);
});

// Sign-in goes through the identity provider embedded at /auth, which checks passwords, emailed
// codes and passkeys and owns recovery (docs/embedded-auth.md).
Route::get('/login', [ProviderLoginController::class, 'redirect'])->name('login');
// Not guest-only: the package refuses a response for a flow this session did not start.
Route::get('/oauth/callback', [ProviderLoginController::class, 'callback'])
    ->middleware('throttle:30,1,oauth-callback')->name('oauth.callback');
// Outside `auth`, so a page left open past its session still ends the provider's session.
Route::post('/logout', [ProviderLoginController::class, 'logout'])->name('logout');

// The confidentiality agreement, for people the provider admitted without registering here.
Route::middleware('auth')->group(function () {
    Route::get('/agreement', [AgreementController::class, 'show'])->name('agreement.show');
    Route::post('/agreement', [AgreementController::class, 'accept'])
        ->middleware('throttle:10,1,agreement')->name('agreement.accept');
});

// Authenticated View routes
Route::middleware(['auth', 'agreement'])->group(function () {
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
        // People are managed in the identity provider's directory administration.
        Route::get('/users', fn () => redirect()->away(IdentityProvider::directoryUrl()))->name('admin.users');
    });
});
