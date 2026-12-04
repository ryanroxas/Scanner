<?php

declare(strict_types=1);

namespace App\Scanner;

final readonly class SiteTarget
{
    public function __construct(
        public int $siteId,
        public string $url,
    ) {}
}
