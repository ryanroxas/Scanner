<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Store;
use App\Scanner\Reporting\ScanCompleted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportingFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_scan_has_reported_at_datetime_cast(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed', 'reported_at' => now()]);

        $this->assertInstanceOf(Carbon::class, $scan->fresh()->reported_at);
    }

    public function test_event_carries_the_scan(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed']);

        $this->assertSame($scan->id, (new ScanCompleted($scan))->scan->id);
    }
}
