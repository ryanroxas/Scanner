<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
    }

    private function completedScan(Store $store): Scan
    {
        return $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()]);
    }

    private function finding(Scan $scan, Store $store, string $fingerprint, string $severity = 'high', string $title = 'Issue', string $checkKey = 'security_headers'): void
    {
        $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => $checkKey,
            'severity' => $severity,
            'title' => $title,
            'detail' => [],
            'fingerprint' => $fingerprint,
            'first_seen_at' => now(),
        ]);
    }

    public function test_diff_marks_new_still_open_and_resolved(): void
    {
        $store = $this->store();

        $prev = $this->completedScan($store);
        $this->finding($prev, $store, 'fp-shared', title: 'Shared');
        $this->finding($prev, $store, 'fp-gone', title: 'Gone');

        $current = $this->completedScan($store);
        $this->finding($current, $store, 'fp-shared', title: 'Shared');
        $this->finding($current, $store, 'fp-new', title: 'Brand New');

        $data = (new ReportBuilder)->build($current);

        $newTitles = array_column($data->newFindings, 'title');
        $resolvedTitles = array_column($data->resolvedFindings, 'title');

        $this->assertSame(['Brand New'], $newTitles);       // fp-new absent from prev
        $this->assertSame(['Gone'], $resolvedTitles);       // fp-gone absent from current
        $this->assertFalse($data->isClean);
        $this->assertSame('High', $data->worstSeverity);
    }

    public function test_groups_by_severity_in_rank_order_and_omits_empty(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);
        $this->finding($scan, $store, 'a', severity: 'low', title: 'Low one');
        $this->finding($scan, $store, 'b', severity: 'critical', title: 'Crit one');

        $data = (new ReportBuilder)->build($scan);

        $this->assertSame(['critical', 'low'], array_keys($data->groupedFindings)); // rank order, medium/high omitted
        $this->assertSame('Critical', $data->worstSeverity);
    }

    public function test_clean_scan_has_no_findings_and_is_clean(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);

        $data = (new ReportBuilder)->build($scan);

        $this->assertTrue($data->isClean);
        $this->assertNull($data->worstSeverity);
        $this->assertSame([], $data->newFindings);
    }

    public function test_advisory_staleness_flag(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);

        // No advisories at all → stale.
        $this->assertTrue((new ReportBuilder)->build($scan)->advisoryStale);

        Advisory::create([
            'source' => 'osv', 'external_id' => 'X', 'ecosystem' => 'composer', 'package' => 'a/b',
            'affected_ranges' => [], 'fixed_versions' => [], 'severity' => 'high', 'cvss' => null,
            'summary' => 's', 'references' => [], 'synced_at' => now(),
        ]);
        $this->assertFalse((new ReportBuilder)->build($scan)->advisoryStale);
    }
}
