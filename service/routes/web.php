<?php

use App\Http\Controllers\OAuthLoginController;
use App\Http\Middleware\EnforcePkceS256;
use App\Http\Middleware\EnsureOAuthEnabled;
use App\Http\Middleware\ValidateOAuthResource;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Route::middleware(EnsureOAuthEnabled::class)->group(function (): void {
    Route::get('/login', [OAuthLoginController::class, 'show'])->name('login');
    Route::post('/login', [OAuthLoginController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('login.store');

    Route::get('/oauth/authorize', [AuthorizationController::class, 'authorize'])
        ->middleware([ValidateOAuthResource::class, EnforcePkceS256::class])
        ->name('passport.authorizations.authorize');

    Route::post('/oauth/authorize', [ApproveAuthorizationController::class, 'approve'])
        ->middleware('auth:web')
        ->name('passport.authorizations.approve');

    Route::delete('/oauth/authorize', [DenyAuthorizationController::class, 'deny'])
        ->middleware('auth:web')
        ->name('passport.authorizations.deny');
});
