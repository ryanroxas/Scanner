<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

final readonly class Package
{
    public function __construct(
        public Ecosystem $ecosystem,
        public string $name,
        public string $version,
    ) {}
}
