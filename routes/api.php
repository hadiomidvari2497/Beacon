<?php

use App\Http\Controllers\Api\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('api.health');
Route::get('/health/dependencies', [HealthController::class, 'dependencies'])
    ->name('api.health.dependencies');
