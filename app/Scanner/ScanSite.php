<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Models\Scan;
use App\Models\Site;

class ScanSite
{
    public function __construct(private ScanRunner $runner) {}

    public function execute(Site $site, string $trigger = 'on_demand'): Scan
    {
        $scan = $site->scans()->create(['trigger' => $trigger, 'status' => 'queued']);
        $target = new SiteTarget($site->id, $site->primary_url);

        return $this->runner->run($target, $scan);
    }
}
