<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Versions\Ecosystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvisoryForPackageTest extends TestCase
{
    use RefreshDatabase;

    private function createAdvisory(array $overrides = []): Advisory
    {
        return Advisory::create(array_merge([
            'source' => 'osv',
            'external_id' => 'GHSA-abcd',
            'ecosystem' => 'composer',
            'package' => 'acme/orm',
            'affected_ranges' => [['introduced' => '1.0.0', 'fixed' => '1.5.0', 'fixed_inclusive' => false]],
            'fixed_versions' => ['1.5.0'],
            'severity' => 'high',
            'cvss' => 'CVSS:3.1/AV:N',
            'summary' => 'SQLi',
            'references' => ['https://example.test/adv'],
            'synced_at' => now(),
        ], $overrides));
    }

    public function test_hydrates_matching_rows_into_cached_advisories(): void
    {
        $row = $this->createAdvisory();

        $result = (new AdvisoryRepository)->forPackage(Ecosystem::Composer, 'acme/orm');

        $this->assertCount(1, $result);
        $adv = $result[0];
        $this->assertSame($row->id, $adv->id);
        $this->assertSame('GHSA-abcd', $adv->externalId);
        $this->assertSame('high', $adv->severity);
        $this->assertSame(['1.5.0'], $adv->fixedVersions);
        $this->assertSame(['https://example.test/adv'], $adv->references);
        $this->assertCount(1, $adv->ranges);
        $this->assertSame('1.0.0', $adv->ranges[0]->introduced);
        $this->assertSame('1.5.0', $adv->ranges[0]->fixed);
        $this->assertFalse($adv->ranges[0]->fixedInclusive);
    }

    public function test_hydrates_open_lower_bound_and_inclusive_fixed(): void
    {
        $this->createAdvisory([
            'external_id' => 'GHSA-open',
            'affected_ranges' => [['fixed' => '2.0.0', 'fixed_inclusive' => true]],
        ]);

        $adv = (new AdvisoryRepository)->forPackage(Ecosystem::Composer, 'acme/orm');
        $range = collect($adv)->firstWhere('externalId', 'GHSA-open')->ranges[0];

        $this->assertNull($range->introduced);      // missing 'introduced' -> null lower bound
        $this->assertSame('2.0.0', $range->fixed);
        $this->assertTrue($range->fixedInclusive);
    }

    public function test_filters_by_ecosystem_and_package(): void
    {
        $this->createAdvisory();                                            // composer acme/orm
        $this->createAdvisory(['external_id' => 'GHSA-npm', 'ecosystem' => 'npm', 'package' => 'acme/orm']);
        $this->createAdvisory(['external_id' => 'GHSA-other', 'package' => 'acme/http']);

        $result = (new AdvisoryRepository)->forPackage(Ecosystem::Composer, 'acme/orm');

        $this->assertCount(1, $result);
        $this->assertSame('GHSA-abcd', $result[0]->externalId);
    }
}
