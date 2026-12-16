<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;
use App\Models\User;
use App\Scanner\Reporting\ScanReportData;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_report_sections_score_by_category(): void
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create([
            'site_id' => $site->id,
            'checks_run' => ['tls_config', 'security_headers', 'seo_title', 'seo_meta_description'],
        ]);
        Finding::factory()->create(['scan_id' => $scan->id, 'site_id' => $site->id, 'check_key' => 'security_headers', 'severity' => Severity::High]);
        Finding::factory()->create(['scan_id' => $scan->id, 'site_id' => $site->id, 'check_key' => 'seo_title', 'severity' => Severity::Medium]);

        $data = ScanReportData::build($scan);
        $sections = collect($data['sections'])->keyBy('key');

        // Security: one high (-15) → 85 / B
        $this->assertSame(85, $sections['security']['score']);
        $this->assertSame('B', $sections['security']['grade']);
        // SEO: one medium (-8) → 92 / A
        $this->assertSame(92, $sections['seo']['score']);
        // Accessibility never ran → not scanned
        $this->assertFalse($sections['accessibility']['scanned']);
        $this->assertNull($sections['accessibility']['score']);
        // Overall = round((85+92)/2) = 89
        $this->assertSame(89, $data['overall_score']);
    }

    public function test_report_page_renders_sections_and_scores(): void
    {
        $site = Site::factory()->create(['name' => 'Report Site']);
        $scan = Scan::factory()->create([
            'site_id' => $site->id,
            'checks_run' => ['seo_title'],
        ]);
        Finding::factory()->create(['scan_id' => $scan->id, 'site_id' => $site->id, 'check_key' => 'seo_title', 'severity' => Severity::Medium, 'title' => 'Page has no <title> tag']);

        $this->get("/scans/{$scan->public_id}/report")
            ->assertOk()
            ->assertSeeText('Site Health & Security Report')
            ->assertSeeText('Report Site')
            ->assertSeeText('Overall score')
            ->assertSeeText('SEO')
            ->assertSeeText('Security')          // section present even if not scanned
            ->assertSeeText('Not scanned')       // for categories with no checks run
            ->assertSeeText('Page has no');       // the finding is listed in its section
    }

    public function test_clean_scanned_category_scores_100(): void
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id, 'checks_run' => ['seo_title', 'seo_canonical']]);

        $data = ScanReportData::build($scan);
        $seo = collect($data['sections'])->firstWhere('key', 'seo');

        $this->assertTrue($seo['scanned']);
        $this->assertSame(100, $seo['score']);
        $this->assertSame('A', $seo['grade']);
    }

    public function test_report_page_notes_code_checks_skipped_without_repository(): void
    {
        $site = Site::factory()->create(['repo_url' => null]);
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'code']);
        $scan = Scan::factory()->create(['site_id' => $site->id, 'checks_run' => []]);

        $this->get("/scans/{$scan->public_id}/report")
            ->assertOk()
            ->assertSeeText('Code checks skipped: no repository configured');
    }
}
