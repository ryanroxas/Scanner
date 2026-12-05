<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Performance;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class DomSizeCheck extends HtmlPageCheck
{
    private const WARN_NODES = 1500;

    public function key(): string
    {
        return 'perf_dom_size';
    }

    public function run(SiteTarget $target): array
    {
        $nodes = $this->document($this->fetch($target))->count('//*');

        if ($nodes < self::WARN_NODES) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            "Large DOM ({$nodes} elements) — raises layout and memory cost",
            ['nodes' => $nodes],
            'dom_size',
        )];
    }
}
