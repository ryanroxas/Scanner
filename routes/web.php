<?php

use App\Models\Scan;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
 * Renders a scan's report email in the browser so it can be iterated on without
 * digging through the mail log.
 *
 * Local only, and deliberately so: this is an unauthenticated, full enumeration of
 * a store's vulnerabilities. It must never answer anywhere it could be reached.
 */
Route::get('/preview/scan/{scan}', function (Scan $scan) {
    abort_unless(app()->environment('local'), 404);

    return (new ScanReportMail((new ReportBuilder)->build($scan)))->render();
});
