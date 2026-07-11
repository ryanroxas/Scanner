<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvisoryRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function advisory(string $summary = 'RCE'): AdvisoryData
    {
        return new AdvisoryData(
            source: 'osv',
            externalId: 'GHSA-xxxx',
            ecosystem: Ecosystem::Composer,
            package: 'symfony/http-kernel',
            ranges: [new VersionRange('6.0.0', '6.2.7')],
            fixedVersions: ['6.2.7'],
            severity: 'high',
            cvss: 'CVSS:3.1/AV:N',
            summary: $summary,
            references: ['https://example.test/adv'],
        );
    }

    public function test_upsert_persists_normalized_row(): void
    {
        (new AdvisoryRepository())->upsert($this->advisory());

        $this->assertDatabaseHas('advisory_cache', [
            'source' => 'osv',
            'external_id' => 'GHSA-xxxx',
            'ecosystem' => 'composer',
            'package' => 'symfony/http-kernel',
            'severity' => 'high',
        ]);

        $row = \App\Models\Advisory::first();
        $this->assertSame([['introduced' => '6.0.0', 'fixed' => '6.2.7', 'fixed_inclusive' => false]], $row->affected_ranges);
        $this->assertSame(['6.2.7'], $row->fixed_versions);
        $this->assertNotNull($row->synced_at);
    }

    public function test_upsert_is_idempotent(): void
    {
        $repo = new AdvisoryRepository();
        $repo->upsert($this->advisory('first'));
        $repo->upsert($this->advisory('updated'));

        $this->assertSame(1, \App\Models\Advisory::count());
        $this->assertSame('updated', \App\Models\Advisory::first()->summary);
    }
}
