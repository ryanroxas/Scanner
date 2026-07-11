<?php

declare(strict_types=1);

namespace App\Scanner\Contracts;

use App\Scanner\FindingData;
use App\Scanner\StoreTarget;

interface Check
{
    public function key(): string;

    public function appliesTo(StoreTarget $target): bool;

    /**
     * @return FindingData[]
     */
    public function run(StoreTarget $target): array;
}
