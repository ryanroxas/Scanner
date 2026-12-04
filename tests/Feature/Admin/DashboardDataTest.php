<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\DashboardData;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardDataTest extends TestCase
{
    use RefreshDatabase;

    private function finding(Scan $scan, Severity $sev, string $key): void
    {
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'store_id' => $scan->store_id,
            'severity' => $sev,
            'check_key' => $key,
        ]);
    }

    public function test_open_posture_counts_only_the_latest_scan_per_store(): void
    {
        $store = Store::factory()->create();
        $old = Scan::factory()->create(['store_id' => $store->id, 'created_at' => now()->subDay()]);
        $this->finding($old, Severity::Critical, 'exposed_paths'); // superseded

        $new = Scan::factory()->create(['store_id' => $store->id, 'created_at' => now()]);
        $this->finding($new, Severity::High, 'security_headers');
        $this->finding($new, Severity::High, 'security_headers');

        $data = DashboardData::build();

        $this->assertSame(1, $data['stats']['stores']);
        $this->assertSame(0, $data['severity']['critical']);  // old scan's critical is not "open"
        $this->assertSame(2, $data['severity']['high']);
        $this->assertSame(2, $data['stats']['open_findings']);
    }

    public function test_top_categories_rank_open_findings_by_check(): void
    {
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);
        $this->finding($scan, Severity::High, 'security_headers');
        $this->finding($scan, Severity::Low, 'security_headers');
        $this->finding($scan, Severity::Medium, 'tls_config');

        $data = DashboardData::build();

        $this->assertSame('security_headers', $data['categories'][0]['key']);
        $this->assertSame(2, $data['categories'][0]['count']);
    }

    public function test_recent_bulletins_come_from_the_advisory_cache(): void
    {
        foreach (['CVE-2025-1111', 'CVE-2025-2222'] as $i => $cve) {
            Advisory::create([
                'source' => 'osv',
                'external_id' => $cve,
                'ecosystem' => 'composer',
                'package' => "acme/pkg{$i}",
                'severity' => 'high',
                'cvss' => '7.5',
                'summary' => 'Example advisory',
                'references' => [],
                'synced_at' => now()->subMinutes($i),
            ]);
        }

        $data = DashboardData::build();

        $this->assertSame(2, $data['stats']['advisories']);
        $this->assertTrue($data['stats']['advisory_fresh']);
        $this->assertCount(2, $data['advisories']);
        $this->assertSame('CVE-2025-1111', $data['advisories']->first()->external_id); // newest first
    }

    public function test_trend_is_oldest_to_newest_with_finding_totals(): void
    {
        $store = Store::factory()->create();
        $s1 = Scan::factory()->create(['store_id' => $store->id, 'created_at' => now()->subDays(2)]);
        $this->finding($s1, Severity::Low, 'security_headers');
        $s2 = Scan::factory()->create(['store_id' => $store->id, 'created_at' => now()->subDay()]);
        $this->finding($s2, Severity::High, 'security_headers');
        $this->finding($s2, Severity::High, 'tls_config');

        $data = DashboardData::build();

        $this->assertSame([1, 2], array_column($data['trend'], 'total')); // oldest→newest
    }

    public function test_handles_an_empty_system(): void
    {
        $data = DashboardData::build();

        $this->assertSame(0, $data['stats']['stores']);
        $this->assertSame(0, $data['stats']['open_findings']);
        $this->assertSame(0, $data['stats']['advisories']);
        $this->assertFalse($data['stats']['advisory_fresh']);
        $this->assertSame([], $data['categories']);
        $this->assertSame([], $data['trend']);
    }
}
