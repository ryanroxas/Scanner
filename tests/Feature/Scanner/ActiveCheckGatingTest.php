<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Site;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\ScanRunner;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActiveCheckGatingTest extends TestCase
{
    use RefreshDatabase;

    /** @param string $key must match the catalog's active/passive classification */
    private function check(string $key): Check
    {
        return new class($key) implements Check
        {
            public function __construct(private string $k) {}

            public function key(): string
            {
                return $this->k;
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return true;
            }

            public function run(SiteTarget $t): array
            {
                return [new FindingData($this->k, Severity::High, 'ran '.$this->k, [], 'x')];
            }
        };
    }

    private function scanFor(Site $site)
    {
        return $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);
    }

    private function runChecks(Site $site): array
    {
        $scan = $this->scanFor($site);
        (new ScanRunner([
            $this->check('security_headers'), // passive (catalog)
            $this->check('open_redirect'),    // active (catalog)
        ]))->run(new SiteTarget($site->id, 'https://shop.test'), $scan);

        return $scan->findings()->pluck('check_key')->all();
    }

    public function test_active_check_runs_only_when_verified_and_authorized(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://shop.test']); // verified
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'active_scanning_authorized' => true]);

        $keys = $this->runChecks($site);

        $this->assertContains('open_redirect', $keys);
        $this->assertContains('security_headers', $keys);
    }

    public function test_active_check_skipped_when_not_authorized(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://shop.test']); // verified
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'active_scanning_authorized' => false]);

        $keys = $this->runChecks($site);

        $this->assertNotContains('open_redirect', $keys);
        $this->assertContains('security_headers', $keys); // passive still runs
    }

    public function test_active_check_skipped_when_unverified_even_if_authorized(): void
    {
        $site = Site::factory()->unverified()->create(['primary_url' => 'https://shop.test']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'active_scanning_authorized' => true]);

        $keys = $this->runChecks($site);

        $this->assertNotContains('open_redirect', $keys);
        $this->assertContains('security_headers', $keys);
    }
}
