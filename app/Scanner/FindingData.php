<?php

declare(strict_types=1);

namespace App\Scanner;

final readonly class FindingData
{
    /**
     * @param  array<string,mixed>  $detail
     */
    public function __construct(
        public string $checkKey,
        public Severity $severity,
        public string $title,
        public array $detail,
        public string $identity,
        public ?int $advisoryId = null,
    ) {}
}
