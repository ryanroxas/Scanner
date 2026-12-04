<?php

declare(strict_types=1);

namespace App\Scanner\Verification;

class SystemDnsTxtLookup implements DnsTxtLookup
{
    public function txtRecords(string $name): array
    {
        // @ suppresses the PHP warning dns_get_record emits on NXDOMAIN / timeout;
        // a failed lookup is simply "no records", never an exception.
        $records = @dns_get_record($name, DNS_TXT);

        if ($records === false || $records === []) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['txt'] ?? '')),
            $records,
        )));
    }
}
