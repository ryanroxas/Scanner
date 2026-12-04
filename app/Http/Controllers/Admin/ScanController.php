<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Scan;
use App\Scanner\Severity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScanController
{
    public function index(): View
    {
        return view('admin.scans.index', [
            'scans' => Scan::with('store')->latest()->get(),
        ]);
    }

    public function show(Request $request, Scan $scan): View
    {
        $scan->load('store');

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

    public function destroy(Scan $scan): RedirectResponse
    {
        $code = $scan->public_id;
        $scan->delete(); // findings cascade at the DB level

        return redirect()
            ->route('admin.scans.index')
            ->with('status', "Scan {$code} deleted.");
    }
}
