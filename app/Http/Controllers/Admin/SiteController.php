<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Site;
use App\Scanner\Checks\CheckCatalog;
use App\Scanner\Checks\ScanTemplate;
use App\Scanner\Reporting\SiteDashboardData;
use App\Scanner\Scheduling\ScanSiteJob;
use App\Scanner\Verification\SiteVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
            'scan_template' => ScanTemplate::DEFAULT,
        ]);

        return redirect()->route('admin.sites.index')
            ->with('status', "Added {$site->name}. Add the DNS TXT record below, then verify to enable scanning.");
    }

    public function show(Site $site): View
    {
        return view('admin.sites.show', SiteDashboardData::build($site));
    }

    public function edit(Site $site): View
    {
        $site->loadMissing('settings');

        return view('admin.sites.edit', [
            'site' => $site,
            'groups' => CheckCatalog::grouped(),
            'templates' => ScanTemplate::all(),
            'template' => $site->settings?->scan_template ?? ScanTemplate::DEFAULT,
            // The checks the current profile resolves to (null = all), used to
            // pre-tick the custom checkboxes.
            'enabled' => $site->settings?->effectiveCheckKeys(),
        ]);
    }

    public function update(Request $request, Site $site): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'primary_url' => ['required', 'url', 'max:255'],
            'frequency' => ['required', 'in:daily,weekly,monthly'],
            'enabled' => ['nullable', 'boolean'],
            'active_scanning_authorized' => ['nullable', 'boolean'],
            'scan_template' => ['required', Rule::in(ScanTemplate::keys())],
            'checks' => ['nullable', 'array'],
            'checks.*' => [Rule::in(CheckCatalog::keys())],
        ]);

        $oldHost = $site->host();

        $site->update([
            'name' => $data['name'],
            'primary_url' => $data['primary_url'],
        ]);

        // Verification is proof of ownership of a specific domain. If the host
        // changes, that proof no longer applies — drop verification so the new
        // domain must be re-verified before it can be scanned.
        if ($site->host() !== $oldHost) {
            $site->forceFill(['verified_at' => null])->save();
        }

        $checks = $data['checks'] ?? [];

        $site->settings()->updateOrCreate([], [
            'frequency' => $data['frequency'],
            'enabled' => (bool) ($data['enabled'] ?? false),
            'active_scanning_authorized' => (bool) ($data['active_scanning_authorized'] ?? false),
            'scan_template' => $data['scan_template'],
            // Only meaningful for the custom template; empty selection means
            // "run everything" rather than a dead scan.
            'enabled_checks' => $checks === [] ? null : array_values($checks),
        ]);

        return redirect()->route('admin.sites.index')->with('status', "Saved changes to {$site->name}.");
    }

    public function scan(Site $site): RedirectResponse
    {
        if (! $site->isVerified()) {
            return redirect()->route('admin.sites.index')
                ->with('error', "Verify domain ownership for {$site->name} before scanning.");
        }

        ScanSiteJob::dispatch($site, 'on_demand');

        return redirect()->route('admin.scans.index')->with('status', "Queued a scan for {$site->name}.");
    }

    public function togglePause(Site $site): RedirectResponse
    {
        $settings = $site->settings()->firstOrCreate([], [
            'enabled' => true,
            'frequency' => 'weekly',
            'next_due_at' => now(),
            'scan_template' => ScanTemplate::DEFAULT,
        ]);

        $settings->update(['enabled' => ! $settings->enabled]);

        $word = $settings->enabled ? 'Resumed' : 'Paused';

        return redirect()->route('admin.sites.index')->with('status', "{$word} scheduled scans for {$site->name}.");
    }

    public function verify(Site $site, SiteVerifier $verifier): RedirectResponse
    {
        if ($verifier->verify($site)) {
            return redirect()->route('admin.sites.index')
                ->with('status', "{$site->name} verified — scanning is enabled.");
        }

        return redirect()->route('admin.sites.index')
            ->with('error', "Could not find the TXT record at {$site->verificationName()}. DNS can take a few minutes to propagate.");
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
