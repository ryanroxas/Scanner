<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The preview renders a store's full vulnerability report with no authentication,
 * so it must exist only in local development.
 */
class ScanReportPreviewRouteTest extends TestCase
{
    use RefreshDatabase;

    private function scan(): Scan
    {
        $store = Store::create(['name' => 'Acme Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed', 'finished_at' => now(), 'summary_counts' => []]);
        $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_page_csp',
            'severity' => 'high',
            'title' => 'Checkout page has a missing or permissive Content-Security-Policy',
            'detail' => ['csp' => ''],
            'fingerprint' => 'fp-1',
            'first_seen_at' => now(),
        ]);

        return $scan;
    }

    public function test_it_renders_the_report_in_local(): void
    {
        $this->app['env'] = 'local';
        $scan = $this->scan();

        $this->get("/preview/scan/{$scan->id}")
            ->assertOk()
            ->assertSee('Security scan report', false)
            ->assertSee('Acme Shop', false)
            ->assertSee('permissive Content-Security-Policy', false);
    }

    public function test_it_is_not_exposed_outside_local(): void
    {
        $scan = $this->scan();
        $this->app['env'] = 'production';

        $this->get("/preview/scan/{$scan->id}")->assertNotFound();
    }

    public function test_unknown_scan_is_not_found(): void
    {
        $this->app['env'] = 'local';

        $this->get('/preview/scan/999')->assertNotFound();
    }

    public function test_hostile_finding_title_stays_inert_in_the_preview(): void
    {
        $this->app['env'] = 'local';
        $store = Store::create(['name' => 'Acme Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed', 'finished_at' => now(), 'summary_counts' => []]);
        $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_script_inventory',
            'severity' => 'info',
            'title' => 'Third-party script on checkout: https://x/[phish](https://evil.example/go)<script>alert(1)</script>.js',
            'detail' => [],
            'fingerprint' => 'fp-2',
            'first_seen_at' => now(),
        ]);

        $response = $this->get("/preview/scan/{$scan->id}")->assertOk();

        $html = $response->getContent();
        $this->assertStringNotContainsString('href="https://evil.example/go"', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }
}
