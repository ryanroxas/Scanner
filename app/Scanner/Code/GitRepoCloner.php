<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use Illuminate\Support\Facades\Process;
use Throwable;

/** Clones with the system git binary; auth travels only via the environment. */
final class GitRepoCloner implements RepoCloner
{
    public function __construct(
        private readonly GitCommandBuilder $builder,
        private readonly int $timeoutSeconds = 120,
    ) {}

    public function clone(RepoSpec $spec, string $dest): void
    {
        try {
            $cmd = $this->builder->build($spec, $dest);
            $result = Process::env($cmd['env'])->timeout($this->timeoutSeconds)->run($cmd['argv']);
        } catch (Throwable $e) {
            throw RepoCloneException::scrubbed('git clone failed: '.$e->getMessage(), $spec);
        }

        if (! $result->successful()) {
            $output = trim($result->errorOutput()."\n".$result->output());

            throw RepoCloneException::scrubbed(
                sprintf('git clone failed (exit %s): %s', $result->exitCode() ?? '?', $output),
                $spec,
            );
        }
    }
}
