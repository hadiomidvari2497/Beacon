<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('beacon:about', function (): void {
    $this->info('Beacon API foundation is ready.');
})->purpose('Display Beacon application status');

Schedule::command('beacon:logs-prune')->dailyAt('03:30')->withoutOverlapping();

Schedule::command('beacon:devices-probe')->everyMinute()->withoutOverlapping(2);

Schedule::command('beacon:alerts-evaluate')->everyMinute()->withoutOverlapping(5);
