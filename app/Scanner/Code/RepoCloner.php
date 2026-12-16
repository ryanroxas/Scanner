<?php

declare(strict_types=1);

namespace App\Scanner\Code;

interface RepoCloner
{
    /**
     * Shallow-clone the repository into $dest (which must not exist yet).
     *
     * @throws RepoCloneException with a message scrubbed of credentials
     */
    public function clone(RepoSpec $spec, string $dest): void;
}
