<?php

use App\Http\Controllers\DemoController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthenticateStaging;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');
Route::get('/v1/demo', DemoController::class)->middleware(AuthenticateStaging::class)->name('demo');
