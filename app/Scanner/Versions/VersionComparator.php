<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

interface VersionComparator
{
    /**
     * @return int <0 if $a < $b, 0 if equal, >0 if $a > $b
     */
    public function compare(string $a, string $b): int;
}
