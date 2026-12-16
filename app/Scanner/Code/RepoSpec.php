<?php

declare(strict_types=1);

namespace App\Scanner\Code;

/** Everything needed to clone a site's source repository. */
final readonly class RepoSpec
{
    public function __construct(
        public string $url,
        public ?string $branch,
        public string $username,
        public ?string $token,
    ) {}
}
