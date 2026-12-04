<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Scanner\ScanSite;
use App\Scanner\Scheduling\ScanSiteJob;
use Illuminate\Console\Command;

class ScanSiteCommand extends Command
{
    protected $signature = 'scanner:scan {site : the site id to scan} {--queue : dispatch the scan to the queue instead of running it now}';

    protected $description = 'Run a passive security scan against a single store on-demand';

    public function handle(ScanSite $scanSite): int
    {
        $site = Site::find($this->argument('site'));

        if ($site === null) {
            $this->error("Site {$this->argument('site')} not found.");

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            ScanSiteJob::dispatch($site, 'on_demand');
            $this->info("Queued a background scan for {$site->name} ({$site->primary_url}).");

            return self::SUCCESS;
        }

        $this->info("Scanning {$site->name} ({$site->primary_url})...");
        $scan = $scanSite->execute($site);

        $findings = $scan->findings()->get();

        $rows = $findings
            ->sortByDesc(fn ($f) => $f->severity->rank())
            ->map(fn ($f) => [$f->severity->value, $f->check_key, $f->title])
            ->values()
            ->all();

        $this->table(['Severity', 'Check', 'Finding'], $rows);
        $this->info("Status: {$scan->status} | ".$findings->count().' finding(s)');

        return self::SUCCESS;
    }
}
