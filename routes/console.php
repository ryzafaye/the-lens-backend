<?php

use Illuminate\Support\Facades\Schedule;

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
