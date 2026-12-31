<?php

use App\Http\Controllers\BusinessController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthenticateStaging;
use App\Http\Middleware\EnsureOAuthEnabled;
use App\Http\Middleware\ValidateOAuthResource;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;

Route::get('/health', HealthController::class)->name('health');
Route::get('/v1/demo', DemoController::class)->middleware(AuthenticateStaging::class)->name('demo');

Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])
    ->middleware([EnsureOAuthEnabled::class, ValidateOAuthResource::class, 'throttle:30,1'])
    ->name('passport.token');

Route::get('/v1/context', BusinessController::class);
Route::post('/v1/query', BusinessController::class);
