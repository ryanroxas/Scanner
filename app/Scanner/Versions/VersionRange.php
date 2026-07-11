<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

final readonly class VersionRange
{
    public function __construct(
        public ?string $introduced,
        public ?string $fixed,
        public bool $fixedInclusive = false,
    ) {}
}
