<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

final readonly class Manifest
{
    /**
     * @param  Package[]  $packages
     */
    public function __construct(
        public array $packages,
    ) {}

    /**
     * @return Package[]
     */
    public function packagesFor(Ecosystem $ecosystem): array
    {
        $seen = [];
        $unique = [];

        foreach ($this->packages as $package) {
            if ($package->ecosystem !== $ecosystem) {
                continue;
            }

            $key = $package->name.'@'.$package->version;
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $package;
        }

        return $unique;
    }
}
