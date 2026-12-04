<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Scanner\Dns\DnsResolver;

class FakeDnsResolver implements DnsResolver
{
    /**
     * @param  array<string,string[]>  $txt   name => TXT strings
     * @param  array<string,string[]>  $caa   name => CAA values
     */
    public function __construct(private array $txt = [], private array $caa = []) {}

    public function txt(string $name): array
    {
        return $this->txt[$name] ?? [];
    }

    public function caa(string $name): array
    {
        return $this->caa[$name] ?? [];
    }
}
