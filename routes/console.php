<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('articles:auto-archive')->daily();

Schedule::command('reports:send-digest weekly')
    ->weeklyOn(1, '08:00')
    ->timezone('Asia/Manila');

Schedule::command('reports:send-digest monthly')
    ->monthlyOn(1, '08:00')
    ->timezone('Asia/Manila');

Schedule::command('reports:send-digest yearly')
    ->yearlyOn(1, 1, '08:00')
    ->timezone('Asia/Manila');
