<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('beacon:about', function (): void {
    $this->info('Beacon API foundation is ready.');
})->purpose('Display Beacon application status');
