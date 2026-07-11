<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\StoreTarget;
use RuntimeException;

/**
 * Reads lockfiles the control-plane has staged per store on local disk. Thin
 * filesystem glue over the (unit-tested) parsers; the null-when-absent path is
 * what keeps a manifest-less store from being reported as audited-clean.
 */
class FilesystemManifestProvider implements ManifestProvider
{
    public function __construct(
        private ComposerLockParser $composer,
        private PackageLockParser $npm,
        private string $basePath,
    ) {}

    public function manifestFor(StoreTarget $target): ?Manifest
    {
        $dir = rtrim($this->basePath, '/')."/{$target->storeId}";

        $packages = [];
        $found = false;

        $composerLock = "{$dir}/composer.lock";
        if (is_file($composerLock)) {
            $found = true;
            // Suppress the built-in warning; the false return is handled loudly below.
            $contents = @file_get_contents($composerLock);
            if ($contents === false) {
                throw new RuntimeException("Unable to read composer.lock for store {$target->storeId}");
            }
            $packages = array_merge($packages, $this->composer->parse($contents));
        }

        $packageLock = "{$dir}/package-lock.json";
        if (is_file($packageLock)) {
            $found = true;
            // Suppress the built-in warning; the false return is handled loudly below.
            $contents = @file_get_contents($packageLock);
            if ($contents === false) {
                throw new RuntimeException("Unable to read package-lock.json for store {$target->storeId}");
            }
            $packages = array_merge($packages, $this->npm->parse($contents));
        }

        return $found ? new Manifest($packages) : null;
    }
}
