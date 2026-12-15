<?php

use App\Console\Commands\AutoStartFiscalYear;
use App\Console\Commands\Cbms\CbmsRetryFailed;
use App\Console\Commands\Cbms\CbmsSendPending;
use App\Console\Commands\Cbms\CbmsSyncNightly;
use App\Console\Commands\PruneBackups;
use App\Console\Commands\RunDailyBackups;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(AutoStartFiscalYear::class)->daily();

Schedule::command(RunDailyBackups::class)->dailyAt('20:00')->timezone('Asia/Kathmandu')->withoutOverlapping();
Schedule::command(PruneBackups::class)->dailyAt('20:30')->timezone('Asia/Kathmandu')->withoutOverlapping();

// IRD CBMS reporting (each command loops the tenants that enabled it). The
// overlap mutex expires after 120 minutes so a crashed run cannot block the
// next one for the default 24 hours.
Schedule::command(CbmsSendPending::class)->hourly()->timezone('Asia/Kathmandu')->withoutOverlapping(120);
Schedule::command(CbmsRetryFailed::class)->hourlyAt(30)->timezone('Asia/Kathmandu')->withoutOverlapping(120);
Schedule::command(CbmsSyncNightly::class)->dailyAt('00:05')->timezone('Asia/Kathmandu')->withoutOverlapping(120);
