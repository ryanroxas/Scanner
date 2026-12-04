<?php

declare(strict_types=1);

namespace App\Scanner\Dns;

class SystemDnsResolver implements DnsResolver
{
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);
        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['txt'] ?? '')),
            $records,
        )));
    }

    public function caa(string $name): array
    {
        // DNS_CAA exists on PHP 7.0.16+/7.1.2+; guard anyway for exotic builds.
        if (! defined('DNS_CAA')) {
            return [];
        }

        $records = @dns_get_record($name, DNS_CAA);
        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (array $r): string => trim(
                ($r['flags'] ?? 0).' '.($r['tag'] ?? '').' '.($r['value'] ?? '')
            ),
            $records,
        )));
    }
}
