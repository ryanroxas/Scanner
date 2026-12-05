<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

final readonly class AdvisoryData
{
    /**
     * @param  VersionRange[]  $ranges
     * @param  string[]  $fixedVersions
     * @param  string[]  $references
     */
    public function __construct(
        public string $source,
        public string $externalId,
        public Ecosystem $ecosystem,
        public string $package,
        public array $ranges,
        public array $fixedVersions,
        public ?string $severity,
        public ?string $cvss,
        public ?string $summary,
        public array $references,
        public ?string $details = null,
    ) {}
}
