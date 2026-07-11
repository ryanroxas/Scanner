<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Models\Scan;
use App\Models\Store;

class ScanStore
{
    public function __construct(private ScanRunner $runner) {}

    public function execute(Store $store, string $trigger = 'on_demand'): Scan
    {
        $scan = $store->scans()->create(['trigger' => $trigger, 'status' => 'queued']);
        $target = new StoreTarget($store->id, $store->primary_url);

        return $this->runner->run($target, $scan);
    }
}
