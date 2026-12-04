<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\Dns\DnsResolver;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Support\Str;

/**
 * Checks the domain's email-authentication DNS records. Missing SPF or DMARC
 * lets anyone spoof mail from the domain (phishing, BEC).
 */
class DnsEmailAuthCheck implements Check
{
    public function __construct(private DnsResolver $dns) {}

    public function key(): string
    {
        return 'dns_email_auth';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return $this->domain($target->url) !== '';
    }

    public function run(SiteTarget $target): array
    {
        $domain = $this->domain($target->url);
        $findings = [];

        $txt = $this->dns->txt($domain);
        $hasSpf = $this->any($txt, '/^v=spf1\b/i');
        if (! $hasSpf) {
            $findings[] = new FindingData(
                $this->key(),
                Severity::Medium,
                'No SPF record — mail from this domain can be spoofed',
                ['domain' => $domain],
                'spf_missing',
            );
        }

        $dmarc = $this->dns->txt('_dmarc.'.$domain);
        $dmarcRecord = $this->first($dmarc, '/^v=DMARC1\b/i');
        if ($dmarcRecord === null) {
            $findings[] = new FindingData(
                $this->key(),
                Severity::Medium,
                'No DMARC record — spoofed mail will not be rejected',
                ['domain' => '_dmarc.'.$domain],
                'dmarc_missing',
            );
        } elseif (preg_match('/\bp=none\b/i', $dmarcRecord)) {
            $findings[] = new FindingData(
                $this->key(),
                Severity::Low,
                'DMARC policy is p=none — spoofing is monitored but not blocked',
                ['record' => $dmarcRecord],
                'dmarc_policy_none',
            );
        }

        return $findings;
    }

    /** @param string[] $records */
    private function any(array $records, string $pattern): bool
    {
        return $this->first($records, $pattern) !== null;
    }

    /** @param string[] $records */
    private function first(array $records, string $pattern): ?string
    {
        foreach ($records as $record) {
            if (preg_match($pattern, trim($record))) {
                return trim($record);
            }
        }

        return null;
    }

    private function domain(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return (string) Str::of($host)->lower()->ltrim('.')->replaceFirst('www.', '');
    }
}
