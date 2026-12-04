<?php

use App\Scanner\Scheduling\DispatchDueScansJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dispatch due per-store scans every minute (jittered inside the job).
Schedule::job(new DispatchDueScansJob)->everyMinute()->withoutOverlapping();

// Refresh the shared advisory cache daily (own cadence, independent of scan volume).
Schedule::command('scanner:advisory-sync')->daily();

// Re-check DNS ownership daily; a site whose TXT record is gone loses verification
// and stops being scanned until it is re-verified.
Schedule::command('scanner:verify-sites')->daily();
