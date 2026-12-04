<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Scanner\Verification\DnsTxtLookup;

class FakeDnsTxtLookup implements DnsTxtLookup
{
    /** @param array<string,string[]> $records name => TXT strings */
    public function __construct(private array $records = []) {}

    /** @param string[] $txt */
    public function set(string $name, array $txt): void
    {
        $this->records[$name] = $txt;
    }

    public function txtRecords(string $name): array
    {
        return $this->records[$name] ?? [];
    }
}
