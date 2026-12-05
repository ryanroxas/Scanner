<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;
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
        $alpha = Site::factory()->create(['name' => 'Alpha Site']);
        $bravo = Site::factory()->create(['name' => 'Bravo Site']);

        $oldest = Scan::factory()->create(['site_id' => $alpha->id, 'created_at' => now()->subDays(2)]);
        Scan::factory()->create(['site_id' => $bravo->id, 'created_at' => now()->subDay()]);
        $newest = Scan::factory()->create([
            'site_id' => $bravo->id,
            'created_at' => now(),
            'summary_counts' => ['critical' => 7, 'high' => 2],
        ]);

        $response = $this->get('/scans');

        $response->assertOk();
        $response->assertSeeText('Alpha Site');
        $response->assertSeeText('Bravo Site');
        $response->assertSeeText('7');                       // critical count rendered
        $response->assertSeeInOrder([$newest->public_id, $oldest->public_id]); // newest first
    }

    public function test_index_shows_a_running_scan_as_in_progress(): void
    {
        $site = Site::factory()->create();
        Scan::factory()->create(['site_id' => $site->id, 'status' => 'running', 'finished_at' => null]);

        $this->get('/scans')
            ->assertOk()
            ->assertSee('data-scans-live', false) // live auto-refresh wired up
            ->assertSeeText('In progress');
    }

    public function test_rows_endpoint_returns_just_the_table_rows(): void
    {
        $site = Site::factory()->create(['name' => 'Rows Site']);
        $scan = Scan::factory()->create([
            'site_id' => $site->id,
            'status' => 'completed',
            'summary_counts' => ['high' => 4],
        ]);

        $response = $this->get('/scans/rows');

        $response->assertOk();
        $response->assertSeeText($scan->public_id);
        $response->assertSeeText('Rows Site');
        $response->assertSeeText('Completed');
        $response->assertSeeText('4');
        $response->assertSee('data-row-href', false); // whole row links to the scan
        // Partial only — not the full page chrome.
        $response->assertDontSee('<html', false);
        $response->assertDontSeeText('All scans');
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
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);
        $advisory = \App\Models\Advisory::create([
            'source' => 'osv',
            'external_id' => 'CVE-2025-0001',
            'ecosystem' => 'composer',
            'package' => 'acme/widget',
            'references' => [],
        ]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'site_id' => $site->id,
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

    public function test_show_renders_the_advisory_bulletin_with_details_and_meta(): void
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);
        $advisory = \App\Models\Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-xxxx-yyyy-zzzz',
            'ecosystem' => 'composer',
            'package' => 'acme/orm',
            'severity' => 'high',
            'cvss' => '9.8',
            'summary' => 'SQL injection in acme/orm',
            'details' => "## Impact\nAttacker can run arbitrary SQL.\n\n- bullet one\n- bullet two",
            'fixed_versions' => ['2.1.0'],
            'references' => [],
        ]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'site_id' => $site->id,
            'title' => 'Vulnerable dependency',
            'severity' => Severity::High,
            'check_key' => 'composer_audit',
            'advisory_id' => $advisory->id,
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSee('Advisory bulletin')
            ->assertSee('GHSA-xxxx-yyyy-zzzz')
            ->assertSee('CVSS 9.8')
            ->assertSee('Fixed in 2.1.0')
            ->assertSee('SQL injection in acme/orm')
            ->assertSee('<h2>Impact</h2>', false)   // markdown rendered to HTML
            ->assertSee('<li>bullet one</li>', false);
    }

    public function test_advisory_bulletin_markdown_strips_raw_html(): void
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);
        $advisory = \App\Models\Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-evil',
            'ecosystem' => 'npm',
            'package' => 'left-pad',
            'summary' => null,
            'details' => "Safe text <script>alert('xss')</script> more text",
            'references' => [],
        ]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'site_id' => $site->id,
            'title' => 'Vulnerable dependency',
            'severity' => Severity::High,
            'check_key' => 'npm_audit',
            'advisory_id' => $advisory->id,
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSee('Safe text')
            ->assertDontSee('<script>alert', false);
    }

    public function test_show_renders_standard_reference_for_a_config_finding(): void
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);
        Finding::factory()->create([
            'scan_id' => $scan->id,
            'site_id' => $site->id,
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
        $site = Site::factory()->create(['name' => 'Empty Site']);
        $scan = Scan::factory()->create([
            'site_id' => $site->id,
            'status' => 'error',
            'summary_counts' => null,
        ]);

        $this->get("/scans/{$scan->public_id}")
            ->assertOk()
            ->assertSeeText('Empty Site');
    }

    private function scanWithFindings(): Scan
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);

        foreach ([
            ['title' => 'LowFinding', 'severity' => Severity::Low],
            ['title' => 'CritFinding', 'severity' => Severity::Critical],
            ['title' => 'MedFinding', 'severity' => Severity::Medium],
        ] as $f) {
            Finding::factory()->create([
                'scan_id' => $scan->id,
                'site_id' => $site->id,
                'title' => $f['title'],
                'severity' => $f['severity'],
            ]);
        }

        return $scan;
    }
}
