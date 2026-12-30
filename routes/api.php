<?php

use App\Http\Controllers\Api\AgentDownloadController;
use App\Http\Controllers\Api\AgentEnrollmentController;
use App\Http\Controllers\Api\AgentEventController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\AlertRuleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\IngestStatusController;
use App\Http\Controllers\Api\NetworkAnalyticsController;
use App\Http\Controllers\Api\NotificationChannelController;
use App\Http\Controllers\Api\PublicAgentDownloadController;
use App\Http\Controllers\Api\RemoteAgentInstallationController;
use App\Http\Controllers\Api\SavedSearchController;
use App\Http\Controllers\Api\SourceController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('api.health');
Route::get('/health/dependencies', [HealthController::class, 'dependencies'])
    ->name('api.health.dependencies');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:6,1')
    ->name('api.auth.login');

Route::get('/agent/download/{file}', PublicAgentDownloadController::class)
    ->where('file', '[A-Za-z0-9._-]+')
    ->middleware('throttle:60,1')
    ->name('api.agent.download');

Route::middleware('auth.api')->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

    Route::middleware('role:admin,operator,viewer')->group(function (): void {
        Route::get('/agents/download/{file}', AgentDownloadController::class)
            ->where('file', '[A-Za-z0-9._-]+')
            ->name('api.agents.download');
        Route::get('/events', [EventController::class, 'index'])->name('api.events.index');
        Route::get('/saved-searches', [SavedSearchController::class, 'index'])->name('api.saved-searches.index');
        Route::post('/saved-searches', [SavedSearchController::class, 'store'])->name('api.saved-searches.store');
        Route::delete('/saved-searches/{savedSearch}', [SavedSearchController::class, 'destroy'])->whereNumber('savedSearch')->name('api.saved-searches.destroy');
        Route::get('/alerts', [AlertController::class, 'index'])->name('api.alerts.index');
        Route::get('/analytics/network', NetworkAnalyticsController::class)->name('api.analytics.network');
        Route::get('/events/{event}', [EventController::class, 'show'])
            ->where('event', '[A-Fa-f0-9]{24}|[0-9]+')
            ->name('api.events.show');
    });

    Route::middleware('role:admin,operator')->group(function (): void {
        Route::get('/ingest/status', IngestStatusController::class)->name('api.ingest.status');
        Route::apiResource('alert-rules', AlertRuleController::class)
            ->parameters(['alert-rules' => 'rule'])
            ->except(['show']);
        Route::apiResource('devices', DeviceController::class);
        Route::post('/devices/{device}/ssh/test', [RemoteAgentInstallationController::class, 'test'])
            ->name('api.devices.ssh.test');
        Route::post('/devices/{device}/ssh/install', [RemoteAgentInstallationController::class, 'install'])
            ->name('api.devices.ssh.install');
        Route::post('/devices/{device}/token/rotate', [DeviceController::class, 'rotateToken'])
            ->name('api.devices.token.rotate');
        Route::apiResource('devices.sources', SourceController::class)
            ->only(['index', 'store', 'update', 'destroy']);
    });

    Route::middleware('role:admin')->group(function (): void {
        Route::apiResource('notification-channels', NotificationChannelController::class)
            ->parameters(['notification-channels' => 'channel'])
            ->except(['show']);
        Route::post('/notification-channels/{channel}/test', [NotificationChannelController::class, 'test'])
            ->name('api.notification-channels.test');
    });

    Route::get('/admin/access-check', fn () => response()->json(['status' => 'ok']))
        ->middleware('role:admin')
        ->name('api.admin.access-check');
});

Route::post('/devices/{device}/heartbeat', [DeviceController::class, 'heartbeat'])
    ->middleware('auth.device')
    ->name('api.devices.heartbeat');

Route::post('/agent/enroll', AgentEnrollmentController::class)
    ->middleware('throttle:10,1')
    ->name('api.agent.enroll');

Route::post('/devices/{device}/events', AgentEventController::class)
    ->middleware('auth.device')
    ->name('api.devices.events');
