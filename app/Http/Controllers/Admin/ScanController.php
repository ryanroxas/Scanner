<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Scan;
use App\Scanner\Reporting\ScanReportData;
use App\Scanner\Severity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScanController
{
    public function index(): View
    {
        return view('admin.scans.index', [
            'scans' => Scan::with('site')->latest()->get(),
        ]);
    }

    /** Just the table rows, for the live auto-refresh poll on the scans page. */
    public function rows(): View
    {
        return view('admin.scans._rows', [
            'scans' => Scan::with('site')->latest()->get(),
        ]);
    }

    public function show(Request $request, Scan $scan): View
    {
        $scan->load('site');

        $filter = ($q = $request->query('severity')) ? Severity::tryFrom($q) : null;

        $findings = $scan->findings()->with('advisory')->get()
            ->sortByDesc(fn ($f) => $f->severity->rank())
            ->when($filter, fn ($c) => $c->where('severity', $filter))
            ->values();

        return view('admin.scans.show', [
            'scan' => $scan,
            'findings' => $findings,
            'severity' => $filter?->value,
            'severities' => Severity::cases(),
        ]);
    }

    public function report(Scan $scan): View
    {
        $scan->load('site');

        return view('admin.scans.report', ScanReportData::build($scan));
    }

    public function destroy(Scan $scan): RedirectResponse
    {
        $code = $scan->public_id;
        $scan->delete(); // findings cascade at the DB level

        return redirect()
            ->route('admin.scans.index')
            ->with('status', "Scan {$code} deleted.");
    }
}
