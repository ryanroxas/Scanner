<?php

declare(strict_types=1);

namespace App\Scanner\Code;

/** A cloned repository checkout for one scan, with a per-workspace result memo. */
final class RepoWorkspace
{
    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(public readonly string $path) {}

    /** Run $fn once per key for this workspace and cache its result. */
    public function memo(string $key, callable $fn): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $fn();
        }

        return $this->memo[$key];
    }
}
