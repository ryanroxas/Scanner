<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\ComposerVersionComparator;
use PHPUnit\Framework\TestCase;

class ComposerVersionComparatorTest extends TestCase
{
    private ComposerVersionComparator $cmp;

    protected function setUp(): void
    {
        $this->cmp = new ComposerVersionComparator();
    }

    public function test_orders_release_versions(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0', '1.2.1'));
        $this->assertGreaterThan(0, $this->cmp->compare('2.0.0', '1.9.9'));
        $this->assertSame(0, $this->cmp->compare('1.2.3', '1.2.3.0'));
    }

    public function test_prerelease_is_lower_than_release(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0-beta1', '1.2.0'));
        $this->assertLessThan(0, $this->cmp->compare('1.2.0-alpha', '1.2.0-beta'));
    }
}
