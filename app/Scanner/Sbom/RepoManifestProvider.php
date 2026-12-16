<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\SiteTarget;
use RuntimeException;

/**
 * Prefers the lockfiles at the root of the scan's repository clone; falls back
 * to the staged per-site manifest when the clone has none (or there is no clone).
 * Symlinked lockfiles are ignored: the repository is untrusted and could point
 * them anywhere on the host.
 */
class RepoManifestProvider implements ManifestProvider
{
    public function __construct(
        private FilesystemManifestProvider $fallback,
        private ComposerLockParser $composer,
        private PackageLockParser $npm,
    ) {}

    public function manifestFor(SiteTarget $target): ?Manifest
    {
        if ($target->workspace === null) {
            return $this->fallback->manifestFor($target);
        }

        $root = rtrim($target->workspace->path, '/');
        $packages = [];
        $found = false;

        $composerLock = $this->readLockfile("{$root}/composer.lock");
        if ($composerLock !== null) {
            $found = true;
            $packages = array_merge($packages, $this->composer->parse($composerLock));
        }

        $packageLock = $this->readLockfile("{$root}/package-lock.json");
        if ($packageLock !== null) {
            $found = true;
            $packages = array_merge($packages, $this->npm->parse($packageLock));
        }

        return $found ? new Manifest($packages) : $this->fallback->manifestFor($target);
    }

    /** Contents of a regular, non-symlinked file, or null when absent/symlinked. */
    private function readLockfile(string $path): ?string
    {
        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        // Suppress the built-in warning; the false return is handled loudly below.
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Unable to read '.basename($path).' from the repository clone');
        }

        return $contents;
    }
}
