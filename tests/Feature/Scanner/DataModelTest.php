<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_scan_finding_relationships_and_casts(): void
    {
        $store = Store::create(['name' => 'Acme', 'primary_url' => 'https://acme.test', 'owner_email' => 'o@acme.test']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'manifest_source' => 'control_plane']);

        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'running']);
        $finding = $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'security_headers',
            'severity' => Severity::High,
            'title' => 'Missing HSTS',
            'detail' => ['header' => 'Strict-Transport-Security'],
            'fingerprint' => 'abc123',
        ]);

        $this->assertTrue($store->settings->enabled);
        $this->assertSame('weekly', $store->settings->frequency);
        $this->assertSame(Severity::High, $finding->fresh()->severity);
        $this->assertSame(['header' => 'Strict-Transport-Security'], $finding->fresh()->detail);
        $this->assertTrue($scan->findings->contains($finding));
    }
}
