<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use DateTimeImmutable;

class TlsConfigCheck implements Check
{
    public function __construct(private CertificateFetcher $fetcher) {}

    public function key(): string
    {
        return 'tls_config';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return str_starts_with(strtolower($target->url), 'https://');
    }

    public function run(StoreTarget $target): array
    {
        $host = (string) parse_url($target->url, PHP_URL_HOST);
        $cert = $this->fetcher->fetch($host);
        $now = new DateTimeImmutable;

        if ($cert->notAfter < $now) {
            return [new FindingData(
                $this->key(),
                Severity::Critical,
                'TLS certificate has expired',
                ['not_after' => $cert->notAfter->format(DATE_ATOM)],
                'expired',
            )];
        }

        $warningDays = (int) config('scanner.tls_expiry_warning_days', 14);
        if ($cert->notAfter < $now->modify("+{$warningDays} days")) {
            return [new FindingData(
                $this->key(),
                Severity::High,
                'TLS certificate expires soon',
                ['not_after' => $cert->notAfter->format(DATE_ATOM)],
                'expiring',
            )];
        }

        return [];
    }
}
