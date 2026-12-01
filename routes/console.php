<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Each catalog zone is refreshed according to its own refresh interval.
Schedule::command('tinytld:catalog:sync')->everyMinute()->withoutOverlapping()->runInBackground();
