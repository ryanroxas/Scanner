<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Site;
use App\Scanner\Scheduling\ScanSiteJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OnDemandDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_queue_flag_dispatches_scan_store_job_as_on_demand(): void
    {
        Queue::fake();
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $this->artisan('scanner:scan', ['site' => $site->id, '--queue' => true])
            ->assertSuccessful();

        Queue::assertPushed(ScanSiteJob::class, function (ScanSiteJob $job) use ($site) {
            return $job->site->id === $site->id && $job->trigger === 'on_demand';
        });
    }

    public function test_missing_store_with_queue_flag_fails_without_dispatch(): void
    {
        Queue::fake();

        $this->artisan('scanner:scan', ['site' => 999999, '--queue' => true])
            ->assertFailed();

        Queue::assertNothingPushed();
    }
}
