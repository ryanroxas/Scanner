<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

class NpmVersionComparator implements VersionComparator
{
    public function compare(string $a, string $b): int
    {
        [$coreA, $preA] = $this->split($a);
        [$coreB, $preB] = $this->split($b);

        // Compare major.minor.patch numerically.
        for ($i = 0; $i < 3; $i++) {
            $diff = ($coreA[$i] ?? 0) <=> ($coreB[$i] ?? 0);
            if ($diff !== 0) {
                return $diff;
            }
        }

        // A version with a prerelease has LOWER precedence than one without.
        if ($preA === [] && $preB === []) {
            return 0;
        }
        if ($preA === []) {
            return 1;
        }
        if ($preB === []) {
            return -1;
        }

        return $this->comparePrerelease($preA, $preB);
    }

    /**
     * @return array{0: int[], 1: string[]}
     *
     * @throws \InvalidArgumentException if the core is not 1-3 numeric segments
     */
    private function split(string $version): array
    {
        $original = $version;
        $version = ltrim(trim($version), '=v');
        $version = explode('+', $version, 2)[0];          // drop build metadata
        [$core, $pre] = array_pad(explode('-', $version, 2), 2, '');

        $coreStrings = explode('.', $core);
        if (count($coreStrings) > 3) {
            throw new \InvalidArgumentException("Invalid npm version: {$original}");
        }
        foreach ($coreStrings as $part) {
            if ($part === '' || ! ctype_digit($part)) {
                throw new \InvalidArgumentException("Invalid npm version: {$original}");
            }
        }

        $coreParts = array_map('intval', $coreStrings);
        $preParts = $pre === '' ? [] : explode('.', $pre);

        return [$coreParts, $preParts];
    }

    /**
     * @param  string[]  $a
     * @param  string[]  $b
     */
    private function comparePrerelease(array $a, array $b): int
    {
        $len = max(count($a), count($b));

        for ($i = 0; $i < $len; $i++) {
            // A larger set of identifiers has higher precedence if all preceding are equal.
            if (! isset($a[$i])) {
                return -1;
            }
            if (! isset($b[$i])) {
                return 1;
            }

            $idA = $a[$i];
            $idB = $b[$i];
            $numA = ctype_digit($idA);
            $numB = ctype_digit($idB);

            if ($numA && $numB) {
                $diff = (int) $idA <=> (int) $idB;
            } elseif ($numA) {
                $diff = -1;     // numeric identifiers rank lower than alphanumeric
            } elseif ($numB) {
                $diff = 1;
            } else {
                $diff = strcmp($idA, $idB);
            }

            if ($diff !== 0) {
                return $diff < 0 ? -1 : 1;
            }
        }

        return 0;
    }
}
