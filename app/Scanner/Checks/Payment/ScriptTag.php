<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

final readonly class ScriptTag
{
    public function __construct(
        public string $src,
        public ?string $integrity,
    ) {}
}
