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
 * Checks for a DNS CAA record. Without one, any certificate authority may issue
 * certificates for the domain; a CAA record restricts issuance to named CAs.
 */
class DnsCaaCheck implements Check
{
    public function __construct(private DnsResolver $dns) {}

    public function key(): string
    {
        return 'dns_caa';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return $this->domain($target->url) !== '';
    }

    public function run(SiteTarget $target): array
    {
        $domain = $this->domain($target->url);

        if ($this->dns->caa($domain) !== []) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            'No CAA record — any certificate authority may issue certificates for this domain',
            ['domain' => $domain],
            'missing',
        )];
    }

    private function domain(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return (string) Str::of($host)->lower()->ltrim('.')->replaceFirst('www.', '');
    }
}
