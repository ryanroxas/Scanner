<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use App\Scanner\Versions\VersionRange;
use PHPUnit\Framework\TestCase;

class VersionMatcherTest extends TestCase
{
    private VersionMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new VersionMatcher(new ComposerVersionComparator, new NpmVersionComparator);
    }

    public function test_introduced_inclusive_fixed_exclusive(): void
    {
        $range = [new VersionRange('1.0.0', '1.2.3')];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.0.0', $range));  // lower bound inclusive
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.2.2', $range));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '1.2.3', $range)); // fixed is exclusive
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '0.9.9', $range));
    }

    public function test_open_ended_ranges(): void
    {
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '0.0.1', [new VersionRange(null, '2.0.0')]));
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '99.0.0', [new VersionRange('1.0.0', null)]));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Npm, '0.0.1', [new VersionRange('1.0.0', null)]));
    }

    public function test_fixed_inclusive_last_affected(): void
    {
        $range = [new VersionRange('1.0.0', '1.5.0', fixedInclusive: true)];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.5.0', $range));
    }

    public function test_multiple_ranges_any_match(): void
    {
        $ranges = [new VersionRange('1.0.0', '1.1.0'), new VersionRange('2.0.0', '2.0.5')];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '2.0.4', $ranges));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Npm, '1.5.0', $ranges));
    }

    public function test_empty_ranges_is_not_affected(): void
    {
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '1.0.0', []));
    }

    public function test_unparseable_version_is_not_affected_not_fatal(): void
    {
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, 'not-a-version', [new VersionRange('1.0.0', '2.0.0')]));
    }

    public function test_unparseable_npm_version_degrades_to_not_affected(): void
    {
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Npm, 'latest', [new VersionRange(null, '2.0.0')]));
    }
}
