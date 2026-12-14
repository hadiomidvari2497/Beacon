<?php

use App\Console\Commands\CreateUserCommand;
use App\Console\Commands\EvaluateAlertsCommand;
use App\Console\Commands\ProbeDevicesCommand;
use App\Console\Commands\PruneLogEventsCommand;
use App\Console\Commands\SyslogProcessCommand;
use App\Console\Commands\SyslogReceiveCommand;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\AuthenticateDeviceToken;
use App\Http\Middleware\RequireRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        CreateUserCommand::class,
        EvaluateAlertsCommand::class,
        PruneLogEventsCommand::class,
        ProbeDevicesCommand::class,
        SyslogProcessCommand::class,
        SyslogReceiveCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth.api' => AuthenticateApiToken::class,
            'auth.device' => AuthenticateDeviceToken::class,
            'role' => RequireRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
