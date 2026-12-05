<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('nutrition:tick')->everyMinute()->withoutOverlapping()->runInBackground();

Schedule::command('nutrition:poll')
    ->everyTenSeconds()
    ->when(fn () => config('nutrition.telegram_polling'))
    ->runInBackground();
