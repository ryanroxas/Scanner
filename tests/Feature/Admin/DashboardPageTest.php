<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Models\User;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_see_the_dashboard(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_dashboard_renders_widgets_with_data(): void
    {
        $this->actingAs(User::factory()->create());

        $store = Store::factory()->create(['name' => 'Acme Store']);
        $scan = Scan::factory()->create(['store_id' => $store->id, 'summary_counts' => ['high' => 2]]);
        Finding::factory()->create(['scan_id' => $scan->id, 'store_id' => $store->id, 'severity' => Severity::High, 'check_key' => 'security_headers']);
        Finding::factory()->create(['scan_id' => $scan->id, 'store_id' => $store->id, 'severity' => Severity::High, 'check_key' => 'security_headers']);

        Advisory::create([
            'source' => 'osv', 'external_id' => 'CVE-2025-4242', 'ecosystem' => 'composer',
            'package' => 'acme/lib', 'severity' => 'high', 'cvss' => '7.8',
            'summary' => 'Example vulnerability in acme/lib', 'references' => [], 'synced_at' => now(),
        ]);

        $res = $this->get('/');

        $res->assertOk();
        $res->assertSeeText('Security posture');
        $res->assertSeeText('Security bulletins');
        $res->assertSeeText('CVE-2025-4242');                                 // bulletin feed
        $res->assertSee('https://nvd.nist.gov/vuln/detail/CVE-2025-4242');    // linked
        $res->assertSeeText('security_headers');                              // top categories
        $res->assertSeeText('Acme Store');                                    // recent scans
        $res->assertSee(route('admin.scans.show', $scan), false);            // row links to the scan
    }

    public function test_non_cve_bulletins_fall_back_to_an_osv_link(): void
    {
        $this->actingAs(User::factory()->create());

        Advisory::create([
            'source' => 'osv', 'external_id' => 'MAL-2025-18834', 'ecosystem' => 'npm',
            'package' => 'dropcrypt', 'references' => [], 'synced_at' => now(),
        ]);

        $res = $this->get('/');

        $res->assertOk();
        $res->assertSeeText('MAL-2025-18834');
        $res->assertSee('https://osv.dev/vulnerability/MAL-2025-18834');
    }
}
