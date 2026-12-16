<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;

final readonly class ReportData
{
    /**
     * @param  array<string,int>  $summaryCounts
     * @param  array<string, Finding[]>  $groupedFindings
     * @param  array<int, array{title:string,severity:string}>  $newFindings
     * @param  array<int, array{title:string,severity:string}>  $resolvedFindings
     * @param  string[]  $coverageGaps
     * @param  string[]  $notes  checks the profile asked for that could not run, e.g. code checks without a repository
     */
    public function __construct(
        public Site $site,
        public Scan $scan,
        public string $status,
        public array $summaryCounts,
        public array $groupedFindings,
        public array $newFindings,
        public array $resolvedFindings,
        public bool $advisoryStale,
        public array $coverageGaps,
        public bool $isClean,
        public ?string $worstSeverity,
        public array $notes = [],
    ) {}
}
