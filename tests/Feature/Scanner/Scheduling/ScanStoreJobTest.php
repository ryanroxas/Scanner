<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\ScanStore;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ScanStoreJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_runs_scanstore_with_the_job_trigger(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        // Fake ScanStore so the job's orchestration is tested without the real check suite / network.
        $fake = new class extends ScanStore
        {
            public ?Store $seenStore = null;

            public ?string $seenTrigger = null;

            public function __construct() {}

            public function execute(Store $store, string $trigger = 'on_demand'): Scan
            {
                $this->seenStore = $store;
                $this->seenTrigger = $trigger;

                return $store->scans()->create(['trigger' => $trigger, 'status' => 'completed']);
            }
        };

        (new ScanStoreJob($store, 'scheduled'))->handle($fake);

        $this->assertSame($store->id, $fake->seenStore->id);
        $this->assertSame('scheduled', $fake->seenTrigger);
        $this->assertDatabaseHas('scans', ['store_id' => $store->id, 'trigger' => 'scheduled', 'status' => 'completed']);
    }

    public function test_failed_records_a_failed_scan_and_error_finding(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        (new ScanStoreJob($store, 'scheduled'))->failed(new RuntimeException('target unreachable'));

        $this->assertDatabaseHas('scans', ['store_id' => $store->id, 'status' => 'failed', 'error' => 'target unreachable']);

        $scan = Scan::where('store_id', $store->id)->where('status', 'failed')->firstOrFail();
        $this->assertDatabaseHas('findings', [
            'scan_id' => $scan->id,
            'check_key' => 'scan',
            'severity' => 'error',
        ]);
    }
}
