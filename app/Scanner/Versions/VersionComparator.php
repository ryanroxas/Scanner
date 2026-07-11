<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

interface VersionComparator
{
    /**
     * Compare two version strings.
     *
     * @return int <0 if $a < $b, 0 if equal, >0 if $a > $b
     *
     * @throws \Throwable if a version string cannot be parsed/compared;
     *                    callers (e.g. VersionMatcher) are expected to catch
     *                    this and treat the version as non-matching.
     */
    public function compare(string $a, string $b): int;
}
