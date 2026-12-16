<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('tenancies:process-terminations --apply')->dailyAt('09:15')->timezone('Asia/Kuala_Lumpur')->withoutOverlapping(30);

Schedule::command('payment-reminders:dispatch')->dailyAt('09:00')->timezone('Asia/Kuala_Lumpur')->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
