<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Tls;

use App\Scanner\Tls\SocketCertificateFetcher;
use RuntimeException;
use Tests\TestCase;

class SocketCertificateFetcherTest extends TestCase
{
    public function test_throws_on_connection_failure(): void
    {
        $this->expectException(RuntimeException::class);
        // Nothing listens on 127.0.0.1:1 → connection refused → must throw, not hang.
        (new SocketCertificateFetcher)->fetch('127.0.0.1', 1);
    }
}
