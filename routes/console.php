<?php

use App\Jobs\SyncDeviceAttendance;
use App\Support\AttendanceDeviceSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule daily database backup at 2 AM
Schedule::command('backup:database')->dailyAt('02:00')->withoutOverlapping()->onOneServer()
    ->onFailure(function (): void {
        Log::error('The scheduled database backup failed. Run backup:database to see the failure details.');
    });

// Notify about late job orders every morning
Schedule::command('job-orders:notify-late')->dailyAt('06:05')->withoutOverlapping()->onOneServer();

Schedule::command('payroll:generate-monthly-drafts')->monthlyOn(25, '06:15')->withoutOverlapping()->onOneServer();

Schedule::command('accounting:generate-exports')->everyMinute()->withoutOverlapping()->onOneServer();

Schedule::job(new SyncDeviceAttendance)
    ->name('attendance-device-sync')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->when(fn (): bool => (bool) AttendanceDeviceSettings::get('enabled'));
