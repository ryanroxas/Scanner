<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

use Throwable;

class VersionMatcher
{
    public function __construct(
        private ComposerVersionComparator $composer,
        private NpmVersionComparator $npm,
    ) {}

    /**
     * @param  VersionRange[]  $ranges
     */
    public function isAffected(Ecosystem $ecosystem, string $version, array $ranges): bool
    {
        $cmp = $ecosystem === Ecosystem::Composer ? $this->composer : $this->npm;

        foreach ($ranges as $range) {
            try {
                if ($this->inRange($cmp, $version, $range)) {
                    return true;
                }
            } catch (Throwable) {
                // A version we cannot parse/compare degrades to "not in this range".
                // Safe because the caller treats a package with no matched range as
                // simply not-flagged; the malformed input never aborts the scan.
                continue;
            }
        }

        return false;
    }

    private function inRange(VersionComparator $cmp, string $version, VersionRange $range): bool
    {
        if ($range->introduced !== null && $cmp->compare($version, $range->introduced) < 0) {
            return false;
        }

        if ($range->fixed !== null) {
            $c = $cmp->compare($version, $range->fixed);
            if ($range->fixedInclusive ? $c > 0 : $c >= 0) {
                return false;
            }
        }

        return true;
    }
}
