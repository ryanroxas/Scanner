<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class EcosystemTest extends TestCase
{
    public function test_maps_to_and_from_osv_names(): void
    {
        $this->assertSame('Packagist', Ecosystem::Composer->osvName());
        $this->assertSame('npm', Ecosystem::Npm->osvName());
        $this->assertSame(Ecosystem::Composer, Ecosystem::fromOsvName('Packagist'));
        $this->assertSame(Ecosystem::Npm, Ecosystem::fromOsvName('npm'));
        $this->assertNull(Ecosystem::fromOsvName('PyPI'));
    }
}
