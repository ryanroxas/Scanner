<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\NpmVersionComparator;
use PHPUnit\Framework\TestCase;

class NpmVersionComparatorTest extends TestCase
{
    private NpmVersionComparator $cmp;

    protected function setUp(): void
    {
        $this->cmp = new NpmVersionComparator;
    }

    public function test_orders_core_versions(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0', '1.2.1'));
        $this->assertLessThan(0, $this->cmp->compare('1.9.9', '1.10.0'));
        $this->assertGreaterThan(0, $this->cmp->compare('2.0.0', '1.9.9'));
        $this->assertSame(0, $this->cmp->compare('1.2.3', '1.2.3'));
    }

    public function test_prerelease_precedence_matches_semver_spec(): void
    {
        // From semver.org §11: 1.0.0-alpha < 1.0.0-alpha.1 < 1.0.0-alpha.beta
        //   < 1.0.0-beta < 1.0.0-beta.2 < 1.0.0-beta.11 < 1.0.0-rc.1 < 1.0.0
        $ordered = [
            '1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta',
            '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0',
        ];
        for ($i = 0; $i < count($ordered) - 1; $i++) {
            $this->assertLessThan(
                0,
                $this->cmp->compare($ordered[$i], $ordered[$i + 1]),
                "{$ordered[$i]} should be < {$ordered[$i + 1]}",
            );
        }
    }

    public function test_ignores_build_metadata_and_v_prefix(): void
    {
        $this->assertSame(0, $this->cmp->compare('v1.2.3', '1.2.3+build.5'));
    }

    public function test_throws_on_non_semver_version(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cmp->compare('latest', '1.0.0');
    }
}
