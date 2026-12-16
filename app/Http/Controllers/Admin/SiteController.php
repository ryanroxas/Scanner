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
use Illuminate\Validation\ValidationException;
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
            'repo_url' => ['nullable', 'url', 'max:500', 'starts_with:https://', function (string $attr, mixed $value, \Closure $fail): void {
                $parts = parse_url((string) $value);
                if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
                    $fail('The repository URL must not contain credentials; use the token field.');
                }
            }],
            'repo_branch' => ['nullable', 'string', 'regex:/^(?!-)(?!.*\.\.)[A-Za-z0-9._\/-]{1,200}$/'],
            'repo_username' => ['nullable', 'string', 'max:100'],
            'repo_token' => ['nullable', 'string', 'max:2000'],
            'repo_token_remove' => ['nullable', 'boolean'],
        ]);

        // A profile that runs nothing but code checks does nothing without a
        // repository, and would otherwise produce an "all clear" report.
        if (trim((string) ($data['repo_url'] ?? '')) === '' && $this->onlyCodeChecks($data)) {
            throw ValidationException::withMessages([
                'repo_url' => 'This scan profile only runs repository code checks; set a repository URL or choose another template.',
            ]);
        }

        $oldHost = $site->host();
        $oldRepoHost = strtolower((string) parse_url((string) $site->repo_url, PHP_URL_HOST));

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

        $this->updateRepository($site, $data, $oldRepoHost);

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

    /** @param array<string, mixed> $data */
    private function onlyCodeChecks(array $data): bool
    {
        if ($data['scan_template'] === 'code') {
            return true;
        }

        $checks = $data['checks'] ?? [];

        return $data['scan_template'] === ScanTemplate::CUSTOM
            && $checks !== []
            && array_diff($checks, CheckCatalog::codeKeys()) === [];
    }

    /** @param array<string, mixed> $data */
    private function updateRepository(Site $site, array $data, string $oldRepoHost): void
    {
        $url = trim((string) ($data['repo_url'] ?? ''));

        if ($url === '') {
            $site->forceFill([
                'repo_url' => null, 'repo_branch' => null, 'repo_username' => null, 'repo_token' => null,
            ])->save();

            return;
        }

        $site->repo_url = $url;
        $site->repo_branch = filled($data['repo_branch'] ?? null) ? $data['repo_branch'] : null;
        $site->repo_username = filled($data['repo_username'] ?? null) ? $data['repo_username'] : null;

        $newToken = (string) ($data['repo_token'] ?? '');
        if (trim($newToken) !== '') {
            $site->repo_token = $newToken;
        } elseif (! empty($data['repo_token_remove'])) {
            $site->repo_token = null;
        } elseif (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $oldRepoHost) {
            // Never send a stored token to a different host.
            $site->repo_token = null;
        }

        $site->save();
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
