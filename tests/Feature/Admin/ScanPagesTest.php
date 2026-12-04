<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Models\User;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_root_shows_the_dashboard(): void
    {
        $this->get('/')->assertOk()->assertSeeText('Security posture');
    }

    public function test_index_lists_scans_newest_first_with_severity_counts(): void
    {
        $alpha = Store::factory()->create(['name' => 'Alpha Store']);
        $bravo = Store::factory()->create(['name' => 'Bravo Store']);

        $oldest = Scan::factory()->create(['store_id' => $alpha->id, 'created_at' => now()->subDays(2)]);
        Scan::factory()->create(['store_id' => $bravo->id, 'created_at' => now()->subDay()]);
        $newest = Scan::factory()->create([
            'store_id' => $bravo->id,
            'created_at' => now(),
            'summary_counts' => ['critical' => 7, 'high' => 2],
        ]);

        $response = $this->get('/scans');

        $response->assertOk();
        $response->assertSeeText('Alpha Store');
        $response->assertSeeText('Bravo Store');
        $response->assertSeeText('7');                       // critical count rendered
        $response->assertSeeInOrder([$newest->public_id, $oldest->public_id]); // newest first
    }

    public function test_show_lists_findings_sorted_by_severity_desc(): void
    {
        $scan = $this->scanWithFindings();

        $response = $this->get("/scans/{$scan->public_id}");

        $response->assertOk();
        $response->assertSeeInOrder(['CritFinding', 'MedFinding', 'LowFinding']);
    }

    public function test_show_filters_by_severity_query(): void
    {
        $scan = $this->scanWithFindings();

        $response = $this->get("/scans/{$scan->public_id}?severity=critical");

        $response->assertOk();
        $response->assertSeeText('CritFinding');
        $response->assertDontSeeText('LowFinding');
    }

    public function test_show_renders_cve_reference_link_for_a_finding_with_an_advisory(): void
    {
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);
        $advisory = \App\Models\Advisory::create([
            'source' => 'osv',
            'external_id' => 'CVE-2025-0001',
            'ecosystem' => 'composer',
            'package' => 'acme/widget',
            'references' => [],
        ]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'store_id' => $store->id,
            'title' => 'Vulnerable dependency',
            'severity' => Severity::High,
            'check_key' => 'composer_audit',
            'advisory_id' => $advisory->id,
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSee('CVE-2025-0001')
            ->assertSee('https://nvd.nist.gov/vuln/detail/CVE-2025-0001');
    }

    public function test_show_renders_standard_reference_for_a_config_finding(): void
    {
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'store_id' => $store->id,
            'title' => 'Missing Content-Security-Policy header',
            'severity' => Severity::High,
            'check_key' => 'security_headers',
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSee('owasp.org/www-project-secure-headers');
    }

    public function test_show_renders_empty_state_for_scan_without_findings(): void
    {
        $store = Store::factory()->create(['name' => 'Empty Store']);
        $scan = Scan::factory()->create([
            'store_id' => $store->id,
            'status' => 'error',
            'summary_counts' => null,
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSeeText('Empty Store');
    }

    private function scanWithFindings(): Scan
    {
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);

        foreach ([
            ['title' => 'LowFinding', 'severity' => Severity::Low],
            ['title' => 'CritFinding', 'severity' => Severity::Critical],
            ['title' => 'MedFinding', 'severity' => Severity::Medium],
        ] as $f) {
            Finding::factory()->create([
                'scan_id' => $scan->id,
                'store_id' => $store->id,
                'title' => $f['title'],
                'severity' => $f['severity'],
            ]);
        }

        return $scan;
    }
}
