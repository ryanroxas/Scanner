<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\ScanRunner;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanRunnerAdvisoryIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_persists_advisory_id_from_finding(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = Scan::create(['site_id' => $site->id, 'trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check
        {
            public function key(): string
            {
                return 'composer_audit';
            }

            public function appliesTo(SiteTarget $target): bool
            {
                return true;
            }

            public function run(SiteTarget $target): array
            {
                return [new FindingData('composer_audit', Severity::High, 'Vulnerable dep', ['x' => 1], 'pkg@1.0:GHSA-1', 42)];
            }
        };

        (new ScanRunner([$check]))->run(new SiteTarget($site->id, 'https://shop.test'), $scan);

        $this->assertDatabaseHas('findings', [
            'scan_id' => $scan->id,
            'check_key' => 'composer_audit',
            'advisory_id' => 42,
        ]);
    }

    public function test_non_sbom_finding_has_null_advisory_id(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = Scan::create(['site_id' => $site->id, 'trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check
        {
            public function key(): string
            {
                return 'security_headers';
            }

            public function appliesTo(SiteTarget $target): bool
            {
                return true;
            }

            public function run(SiteTarget $target): array
            {
                return [new FindingData('security_headers', Severity::Low, 'Missing header', [], 'csp')];
            }
        };

        (new ScanRunner([$check]))->run(new SiteTarget($site->id, 'https://shop.test'), $scan);

        $this->assertDatabaseHas('findings', ['check_key' => 'security_headers', 'advisory_id' => null]);
    }
}
