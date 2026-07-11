<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\CertificateInfo;
use DateTimeImmutable;
use Tests\TestCase;

class TlsConfigCheckTest extends TestCase
{
    private function fetcherReturning(DateTimeImmutable $notAfter): CertificateFetcher
    {
        return new class($notAfter) implements CertificateFetcher
        {
            public function __construct(private DateTimeImmutable $notAfter) {}

            public function fetch(string $host, int $port = 443): CertificateInfo
            {
                return new CertificateInfo($this->notAfter, $host);
            }
        };
    }

    public function test_flags_expired_certificate_as_critical(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('-1 day')));
        $findings = $check->run(new StoreTarget(1, 'https://a.test'));

        $expired = collect($findings)->firstWhere('identity', 'expired');
        $this->assertNotNull($expired);
        $this->assertSame(Severity::Critical, $expired->severity);
    }

    public function test_flags_soon_expiring_certificate_as_high(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+3 days')));
        $findings = $check->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame('expiring', $findings[0]->identity);
        $this->assertSame(Severity::High, $findings[0]->severity);
    }

    public function test_no_findings_for_healthy_certificate(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+90 days')));
        $this->assertSame([], $check->run(new StoreTarget(1, 'https://a.test')));
    }

    public function test_skips_non_https_targets(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('-1 day')));
        $this->assertFalse($check->appliesTo(new StoreTarget(1, 'http://a.test')));
    }
}
