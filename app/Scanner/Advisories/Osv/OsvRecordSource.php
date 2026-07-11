<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Versions\Ecosystem;

interface OsvRecordSource
{
    /**
     * @return iterable<array<string,mixed>> decoded OSV records
     */
    public function records(Ecosystem $ecosystem): iterable;
}
