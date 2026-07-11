<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\StoreTarget;

interface ManifestProvider
{
    /**
     * The store's dependency manifest, or null when none is available
     * (SBOM checks then cleanly no-op — they never report a false "clean").
     */
    public function manifestFor(StoreTarget $target): ?Manifest;
}
