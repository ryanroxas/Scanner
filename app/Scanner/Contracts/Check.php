<?php

declare(strict_types=1);

namespace App\Scanner\Contracts;

use App\Scanner\FindingData;
use App\Scanner\SiteTarget;

interface Check
{
    public function key(): string;

    public function appliesTo(SiteTarget $target): bool;

    /**
     * @return FindingData[]
     */
    public function run(SiteTarget $target): array;
}
