<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Performance;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class PageWeightCheck extends HtmlPageCheck
{
    private const WARN_BYTES = 150_000;   // 150 KB

    private const HEAVY_BYTES = 500_000;  // 500 KB

    public function key(): string
    {
        return 'perf_page_weight';
    }

    public function run(SiteTarget $target): array
    {
        $bytes = strlen((string) $this->fetch($target)->body());

        if ($bytes < self::WARN_BYTES) {
            return [];
        }

        $kb = round($bytes / 1024);

        return [new FindingData(
            $this->key(),
            $bytes >= self::HEAVY_BYTES ? Severity::Medium : Severity::Low,
            "Large HTML document ({$kb} KB) — slows first paint",
            ['bytes' => $bytes, 'kb' => $kb],
            'page_weight',
        )];
    }
}
