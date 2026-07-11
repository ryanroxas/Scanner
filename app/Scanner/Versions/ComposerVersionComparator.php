<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;

class ComposerVersionComparator implements VersionComparator
{
    private VersionParser $parser;

    public function __construct()
    {
        $this->parser = new VersionParser;
    }

    /**
     * @throws \UnexpectedValueException if $a or $b is not a valid Composer version
     *                                   (raised by VersionParser::normalize()).
     */
    public function compare(string $a, string $b): int
    {
        $a = $this->parser->normalize($a);
        $b = $this->parser->normalize($b);

        if (Comparator::lessThan($a, $b)) {
            return -1;
        }

        if (Comparator::greaterThan($a, $b)) {
            return 1;
        }

        return 0;
    }
}
