<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Scan;
use App\Models\Site;
use App\Scanner\ScanSite;
use App\Scanner\Scheduling\ScanSiteJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Tests\TestCase;

class ScanSiteJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_runs_scanstore_with_the_job_trigger(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        // Fake ScanSite so the job's orchestration is tested without the real check suite / network.
        $fake = new class extends ScanSite
        {
            public ?Site $seenSite = null;

            public ?string $seenTrigger = null;

            public function __construct() {}

            public function execute(Site $site, string $trigger = 'on_demand'): Scan
            {
                $this->seenSite = $site;
                $this->seenTrigger = $trigger;

                return $site->scans()->create(['trigger' => $trigger, 'status' => 'completed']);
            }
        };

        (new ScanSiteJob($site, 'scheduled'))->handle($fake);

        $this->assertSame($site->id, $fake->seenSite->id);
        $this->assertSame('scheduled', $fake->seenTrigger);
        $this->assertDatabaseHas('scans', ['site_id' => $site->id, 'trigger' => 'scheduled', 'status' => 'completed']);
    }

    public function test_failed_records_a_failed_scan_and_error_finding(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        (new ScanSiteJob($site, 'scheduled'))->failed(new RuntimeException('target unreachable'));

        $this->assertDatabaseHas('scans', ['site_id' => $site->id, 'status' => 'failed', 'error' => 'target unreachable']);

        $scan = Scan::where('site_id', $site->id)->where('status', 'failed')->firstOrFail();
        $this->assertDatabaseHas('findings', [
            'scan_id' => $scan->id,
            'check_key' => 'scan',
            'severity' => 'error',
        ]);
    }

    public function test_overlap_middleware_is_bounded(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $middleware = (new ScanSiteJob($site, 'scheduled'))->middleware()[0];

        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);
        $this->assertSame(900, $middleware->expiresAfter);   // config default
        $this->assertSame(60, $middleware->releaseAfter);     // == $backoff, so overlaps wait-and-retry
    }

    public function test_job_timeout_matches_scan_lock(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $this->assertSame(900, config('scanner.scan_lock_seconds'));   // config default
        $this->assertSame(900, (new ScanSiteJob($site))->timeout);

        config(['scanner.scan_lock_seconds' => 1200]);
        $this->assertSame(1200, (new ScanSiteJob($site))->timeout);
    }

    public function test_timed_out_attempt_fails_instead_of_retrying(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $this->assertTrue((new ScanSiteJob($site))->failOnTimeout);
    }
}
