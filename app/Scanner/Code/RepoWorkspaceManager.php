<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Owns the on-disk lifecycle of repository workspaces: one directory per scan
 * id under the workspace path, swept once older than the scan lock window.
 */
final class RepoWorkspaceManager
{
    private readonly Filesystem $files;

    public function __construct(
        private readonly RepoCloner $cloner,
        private readonly string $workspacePath,
        private readonly int $maxMb,
        private readonly int $staleSeconds,
    ) {
        $this->files = new Filesystem;
    }

    /** Sweep stale workspaces, clone, then enforce the size limit. */
    public function open(RepoSpec $spec, int $scanId): RepoWorkspace
    {
        $base = rtrim($this->workspacePath, '/');
        $dest = $base.'/'.$scanId;

        try {
            $this->files->ensureDirectoryExists($base, 0700);
            $this->sweepStale($base);
            $this->files->deleteDirectory($dest);

            $this->cloner->clone($spec, $dest);

            $bytes = $this->sizeOf($dest);
            if ($bytes > $this->maxMb * 1024 * 1024) {
                throw new RepoCloneException(sprintf(
                    'Repository is too large (%.1f MB; limit %d MB).',
                    $bytes / 1024 / 1024,
                    $this->maxMb,
                ));
            }
        } catch (Throwable $e) {
            $this->files->deleteDirectory($dest);

            throw $e instanceof RepoCloneException
                ? $e
                : RepoCloneException::scrubbed('Repository clone failed: '.$e->getMessage(), $spec);
        }

        return new RepoWorkspace($dest);
    }

    /** Recursively delete the workspace. Never throws. */
    public function close(RepoWorkspace $ws): void
    {
        try {
            $this->files->deleteDirectory($ws->path);
        } catch (Throwable) {
            // Best effort; the next open() sweeps leftovers.
        }
    }

    private function sweepStale(string $base): void
    {
        $cutoff = time() - $this->staleSeconds;

        foreach (new FilesystemIterator($base) as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isDir() && ! $entry->isLink() && $entry->getMTime() < $cutoff) {
                $this->files->deleteDirectory($entry->getPathname());
            }
        }
    }

    /** Total bytes of regular files under $dir; symlinks are neither followed nor counted. */
    private function sizeOf(string $dir): int
    {
        if (! is_dir($dir)) {
            return 0;
        }

        $total = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var SplFileInfo $file */
            if (! $file->isLink() && $file->isFile()) {
                $total += $file->getSize();
            }
        }

        return $total;
    }
}
