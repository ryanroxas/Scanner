<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\Package;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class ManifestTest extends TestCase
{
    public function test_packages_for_filters_by_ecosystem(): void
    {
        $manifest = new Manifest([
            new Package(Ecosystem::Composer, 'acme/orm', '1.2.0'),
            new Package(Ecosystem::Npm, 'left-pad', '1.3.0'),
            new Package(Ecosystem::Composer, 'acme/http', '2.0.0'),
        ]);

        $composer = $manifest->packagesFor(Ecosystem::Composer);
        $this->assertCount(2, $composer);
        $this->assertSame('acme/orm', $composer[0]->name);
        $this->assertSame('acme/http', $composer[1]->name);

        $npm = $manifest->packagesFor(Ecosystem::Npm);
        $this->assertCount(1, $npm);
        $this->assertSame('left-pad', $npm[0]->name);
    }

    public function test_packages_for_empty_manifest_is_empty(): void
    {
        $this->assertSame([], (new Manifest([]))->packagesFor(Ecosystem::Composer));
    }

    public function test_packages_for_dedupes_by_name_and_version(): void
    {
        $manifest = new Manifest([
            new Package(Ecosystem::Npm, 'lodash', '4.17.20'),
            new Package(Ecosystem::Npm, 'lodash', '4.17.20'),   // exact duplicate -> collapse
            new Package(Ecosystem::Npm, 'lodash', '4.17.21'),   // different version -> kept
        ]);

        $npm = $manifest->packagesFor(Ecosystem::Npm);

        $this->assertCount(2, $npm);
        $this->assertSame('4.17.20', $npm[0]->version);
        $this->assertSame('4.17.21', $npm[1]->version);
    }
}
