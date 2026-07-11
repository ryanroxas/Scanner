<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Versions\Ecosystem;

class ComposerAuditCheck extends SbomAuditCheck
{
    public function key(): string
    {
        return 'composer_audit';
    }

    protected function ecosystem(): Ecosystem
    {
        return Ecosystem::Composer;
    }
}
