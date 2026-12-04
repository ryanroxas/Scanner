<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Site;
use App\Scanner\Scheduling\ScanSiteJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteController
{
    public function index(): View
    {
        return view('admin.sites.index', [
            'sites' => Site::with('settings')->withCount('scans')->latest()->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.sites.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'primary_url' => ['required', 'url', 'max:255'],
            'frequency' => ['nullable', 'in:daily,weekly,monthly'],
        ]);

        $site = Site::create([
            'name' => $data['name'],
            'primary_url' => $data['primary_url'],
        ]);

        $site->settings()->create([
            'enabled' => true,
            'frequency' => $data['frequency'] ?? 'weekly',
            'next_due_at' => now(),
        ]);

        return redirect()->route('admin.sites.index')->with('status', "Added {$site->name}.");
    }

    public function scan(Site $site): RedirectResponse
    {
        ScanSiteJob::dispatch($site, 'on_demand');

        return redirect()->route('admin.scans.index')->with('status', "Queued a scan for {$site->name}.");
    }

    public function destroy(Site $site): RedirectResponse
    {
        $name = $site->name;
        $site->delete(); // scans, findings and settings cascade at the DB level

        return redirect()
            ->route('admin.sites.index')
            ->with('status', "Deleted {$name} and all of its scans.");
    }
}
