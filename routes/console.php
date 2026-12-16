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

// Refresh Trivy's vulnerability DB daily. Repository scans run offline
// (--skip-db-update), so this is the only thing that keeps the DB fresh.
Schedule::command('scanner:trivy-db-update')->daily()->withoutOverlapping();
