<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

use DateTimeImmutable;

final readonly class CertificateInfo
{
    public function __construct(
        public DateTimeImmutable $notAfter,
        public string $commonName,
    ) {}
}
