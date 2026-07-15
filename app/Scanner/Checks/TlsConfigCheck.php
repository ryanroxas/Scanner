<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use DateTimeImmutable;
use RuntimeException;

class TlsConfigCheck implements Check
{
    public function __construct(private CertificateFetcher $fetcher) {}

    public function key(): string
    {
        return 'tls_config';
    }

    /**
     * Any web store, however it was registered.
     *
     * This used to require an https:// URL, which meant a store registered by its
     * http:// address was never TLS-assessed and a completely broken endpoint produced
     * zero TLS findings. The registered scheme says nothing about what the store serves:
     * most sites are registered as http:// and redirect to https://.
     */
    public function appliesTo(StoreTarget $target): bool
    {
        $scheme = strtolower((string) parse_url($target->url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    public function run(StoreTarget $target): array
    {
        $host = (string) parse_url($target->url, PHP_URL_HOST);

        try {
            $cert = $this->fetcher->fetch($host);
        } catch (RuntimeException $e) {
            // A store whose TLS endpoint won't complete a handshake is a finding in its
            // own right -- staying silent would report "no TLS problems" for a store
            // that cannot serve HTTPS at all.
            return [new FindingData(
                $this->key(),
                Severity::High,
                "TLS unavailable on {$host}:443 — the certificate could not be inspected",
                ['host' => $host, 'error' => $e->getMessage()],
                'unavailable',
            )];
        }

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
