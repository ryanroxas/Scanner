<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Code\RepoWorkspace;

final readonly class SiteTarget
{
    public function __construct(
        public int $siteId,
        public string $url,
        public ?RepoWorkspace $workspace = null,
    ) {}
}
