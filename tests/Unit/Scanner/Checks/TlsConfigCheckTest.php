<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\CertificateInfo;
use DateTimeImmutable;
use RuntimeException;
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

    private function fetcherThrowing(): CertificateFetcher
    {
        return new class implements CertificateFetcher
        {
            public function fetch(string $host, int $port = 443): CertificateInfo
            {
                throw new RuntimeException("TLS connect to {$host}:{$port} failed: handshake failure");
            }
        };
    }

    /**
     * Previously appliesTo() required an https:// URL, so a store registered by its
     * http:// address was never TLS-assessed at all -- a host with completely broken
     * TLS produced zero TLS findings. Most stores redirect http->https, so the scheme
     * of the registered URL says nothing about whether the store serves TLS.
     */
    public function test_applies_to_http_targets_too(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+90 days')));

        $this->assertTrue($check->appliesTo(new StoreTarget(1, 'http://a.test')));
        $this->assertTrue($check->appliesTo(new StoreTarget(1, 'https://a.test')));
    }

    public function test_http_store_that_serves_tls_is_assessed(): void
    {
        // Registered as http://, but 443 answers -- the usual http->https redirect case.
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('-1 day')));

        $findings = $check->run(new StoreTarget(1, 'http://a.test'));

        $this->assertSame('expired', $findings[0]->identity);
        $this->assertSame(Severity::Critical, $findings[0]->severity);
    }

    public function test_unreachable_tls_is_reported_not_silently_skipped(): void
    {
        $check = new TlsConfigCheck($this->fetcherThrowing());

        $findings = $check->run(new StoreTarget(1, 'https://a.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('tls_config', $findings[0]->checkKey);
        $this->assertSame('unavailable', $findings[0]->identity);
        $this->assertSame(Severity::High, $findings[0]->severity);
    }

    public function test_non_http_targets_are_still_skipped(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+90 days')));

        $this->assertFalse($check->appliesTo(new StoreTarget(1, 'ftp://a.test')));
    }
}
