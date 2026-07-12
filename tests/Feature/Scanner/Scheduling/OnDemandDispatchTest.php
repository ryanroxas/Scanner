<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Store;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OnDemandDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_queue_flag_dispatches_scan_store_job_as_on_demand(): void
    {
        Queue::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $this->artisan('scanner:scan', ['store' => $store->id, '--queue' => true])
            ->assertSuccessful();

        Queue::assertPushed(ScanStoreJob::class, function (ScanStoreJob $job) use ($store) {
            return $job->store->id === $store->id && $job->trigger === 'on_demand';
        });
    }

    public function test_missing_store_with_queue_flag_fails_without_dispatch(): void
    {
        Queue::fake();

        $this->artisan('scanner:scan', ['store' => 999999, '--queue' => true])
            ->assertFailed();

        Queue::assertNothingPushed();
    }
}
