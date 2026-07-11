<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

interface CertificateFetcher
{
    public function fetch(string $host, int $port = 443): CertificateInfo;
}
