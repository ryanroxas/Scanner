<?php

use App\Http\Controllers\Admin\ScanController;
use App\Models\Scan;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('admin.scans.index'));

Route::get('/scans', [ScanController::class, 'index'])->name('admin.scans.index');
Route::get('/scans/{scan}', [ScanController::class, 'show'])->name('admin.scans.show');

/*
 * Renders a scan's report email in the browser. Local only (removed in Task 2,
 * superseded by /scans/{scan}); kept here until then.
 */
Route::get('/preview/scan/{scan}', function (Scan $scan) {
    abort_unless(app()->environment('local'), 404);

    return (new ScanReportMail((new ReportBuilder)->build($scan)))->render();
});
