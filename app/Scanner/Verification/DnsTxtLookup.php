<?php

declare(strict_types=1);

namespace App\Scanner\Verification;

interface DnsTxtLookup
{
    /**
     * Return the TXT record strings published at $name (empty if none / lookup fails).
     *
     * @return string[]
     */
    public function txtRecords(string $name): array;
}
