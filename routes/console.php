<?php

use App\Console\Commands\AutoStartFiscalYear;
use App\Console\Commands\RunDailyBackups;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(AutoStartFiscalYear::class)->daily();

Schedule::command(RunDailyBackups::class)->dailyAt('20:00')->timezone('Asia/Kathmandu')->withoutOverlapping();
