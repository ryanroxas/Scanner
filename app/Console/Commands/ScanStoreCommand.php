<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Store;
use App\Scanner\ScanStore;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Console\Command;

class ScanStoreCommand extends Command
{
    protected $signature = 'scanner:scan {store : the store id to scan} {--queue : dispatch the scan to the queue instead of running it now}';

    protected $description = 'Run a passive security scan against a single store on-demand';

    public function handle(ScanStore $scanStore): int
    {
        $store = Store::find($this->argument('store'));

        if ($store === null) {
            $this->error("Store {$this->argument('store')} not found.");

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            ScanStoreJob::dispatch($store, 'on_demand');
            $this->info("Queued a background scan for {$store->name} ({$store->primary_url}).");

            return self::SUCCESS;
        }

        $this->info("Scanning {$store->name} ({$store->primary_url})...");
        $scan = $scanStore->execute($store);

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
