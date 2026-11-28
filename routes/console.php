<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rodwork:prune')
    ->dailyAt('03:00')
    ->timezone('Africa/Lagos');

Schedule::command('rodwork:expire-subscriptions')
    ->dailyAt('03:00')
    ->timezone('Africa/Lagos');

Schedule::command('rodwork:remind-email-verification')
    ->dailyAt('04:00')
    ->timezone('Africa/Lagos');

Schedule::command('rodwork:hard-close-accounts')
    ->dailyAt('05:00')
    ->timezone('Africa/Lagos');

Schedule::command('rodwork:remind-availability')
    ->hourly()
    ->timezone('Africa/Lagos');
