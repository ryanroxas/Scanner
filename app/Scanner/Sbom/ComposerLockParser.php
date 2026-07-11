<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

class ComposerLockParser
{
    /**
     * @return Package[]
     */
    public function parse(string $contents): array
    {
        $data = json_decode($contents, true);
        if (! is_array($data)) {
            return [];
        }

        $packages = [];

        foreach (['packages', 'packages-dev'] as $section) {
            foreach ($data[$section] ?? [] as $entry) {
                $name = $entry['name'] ?? null;
                $version = $entry['version'] ?? null;

                if (is_string($name) && is_string($version)) {
                    $packages[] = new Package(Ecosystem::Composer, $name, $version);
                }
            }
        }

        return $packages;
    }
}
