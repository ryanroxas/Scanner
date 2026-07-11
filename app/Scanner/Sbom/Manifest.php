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
        return array_values(array_filter(
            $this->packages,
            fn (Package $package) => $package->ecosystem === $ecosystem,
        ));
    }
}
