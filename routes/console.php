<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('factory:reconcile')->everyMinute()->withoutOverlapping();
Schedule::command('factory:cron')->everyMinute()->withoutOverlapping();
Schedule::command('factory:notify')->everyMinute()->withoutOverlapping();
