<?php

declare(strict_types=1);

namespace App\Scanner\Dns;

interface DnsResolver
{
    /**
     * TXT record strings at $name (empty on NXDOMAIN / failure).
     *
     * @return string[]
     */
    public function txt(string $name): array;

    /**
     * CAA record values at $name, formatted "<flags> <tag> <value>"
     * (empty when none are published).
     *
     * @return string[]
     */
    public function caa(string $name): array;
}
