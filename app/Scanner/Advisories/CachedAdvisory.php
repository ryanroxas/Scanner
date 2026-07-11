<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\VersionRange;

final readonly class CachedAdvisory
{
    /**
     * @param  string[]  $references
     * @param  VersionRange[]  $ranges
     * @param  string[]  $fixedVersions
     */
    public function __construct(
        public int $id,
        public string $externalId,
        public ?string $severity,
        public ?string $cvss,
        public ?string $summary,
        public array $references,
        public array $ranges,
        public array $fixedVersions,
    ) {}
}
