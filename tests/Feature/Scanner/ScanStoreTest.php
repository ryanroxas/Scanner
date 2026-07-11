<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use App\Scanner\ScanStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScanStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanning_a_store_persists_a_completed_scan_with_findings(): void
    {
        // Target with no security headers and an exposed .env → guaranteed findings.
        Http::fake([
            'https://vuln.test/.env' => Http::response('APP_KEY=secret', 200),
            '*' => Http::response('ok', 200),
        ]);

        $store = Store::create(['name' => 'Vuln', 'primary_url' => 'https://vuln.test']);

        $scan = app(ScanStore::class)->execute($store);

        $this->assertContains($scan->status, ['completed', 'completed_with_errors']);
        $this->assertGreaterThan(0, $scan->findings()->count());
        $this->assertDatabaseHas('findings', ['store_id' => $store->id, 'check_key' => 'security_headers']);
    }
}
