<?php

declare(strict_types=1);

namespace App\Scanner;

final readonly class StoreTarget
{
    public function __construct(
        public int $storeId,
        public string $url,
    ) {}
}
