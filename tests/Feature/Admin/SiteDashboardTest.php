<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Site;
use App\Models\User;
use App\Scanner\Reporting\SiteDashboardData;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function scanWithFindings(Site $site, array $severities): void
    {
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'completed']);
        foreach ($severities as $i => $sev) {
            $scan->findings()->create([
                'site_id' => $site->id,
                'check_key' => 'security_headers',
                'severity' => $sev,
                'title' => 'f'.$i,
                'fingerprint' => 'fp'.$site->id.'-'.$i,
                'first_seen_at' => now(),
            ]);
        }
    }

    public function test_dashboard_data_is_scoped_to_the_site(): void
    {
        $a = Site::factory()->create();
        $b = Site::factory()->create();
        $this->scanWithFindings($a, [Severity::Critical, Severity::High]);
        $this->scanWithFindings($b, [Severity::Low]);

        $data = SiteDashboardData::build($a);

        $this->assertSame(2, $data['stats']['open_findings']);
        $this->assertSame(1, $data['stats']['critical']);
        $this->assertSame(1, $data['stats']['high']);
        $this->assertSame(0, $data['stats']['low']); // b's low must not leak in
        $this->assertSame(1, $data['stats']['total_scans']);
    }

    public function test_site_show_page_renders(): void
    {
        $site = Site::factory()->create(['name' => 'Overviewable']);
        $this->scanWithFindings($site, [Severity::High]);

        $this->get("/sites/{$site->id}")
            ->assertOk()
            ->assertSeeText('Overviewable')
            ->assertSeeText('Security posture')
            ->assertSeeText('Findings trend');
    }

    public function test_sites_create_route_is_not_shadowed_by_show(): void
    {
        $this->get('/sites/create')->assertOk()->assertSeeText('Add site');
    }
}
