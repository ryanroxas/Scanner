<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Versions\Ecosystem;

class NpmAuditCheck extends SbomAuditCheck
{
    public function key(): string
    {
        return 'npm_audit';
    }

    protected function ecosystem(): Ecosystem
    {
        return Ecosystem::Npm;
    }
}
