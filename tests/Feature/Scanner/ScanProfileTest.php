<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Site;
use App\Models\SiteScanSetting;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\ScanRunner;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanProfileTest extends TestCase
{
    use RefreshDatabase;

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
                return [new FindingData($this->k, Severity::Low, 'ran '.$this->k, [], 'x')];
            }
        };
    }

    public function test_runs_check_profile_semantics(): void
    {
        $null = new SiteScanSetting(['enabled_checks' => null]);
        $this->assertTrue($null->runsCheck('anything')); // null = all

        $subset = new SiteScanSetting(['enabled_checks' => ['security_headers']]);
        $this->assertTrue($subset->runsCheck('security_headers'));
        $this->assertFalse($subset->runsCheck('cookie_flags'));
    }

    public function test_runner_only_runs_checks_in_the_site_profile(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://shop.test']);
        $site->settings()->create([
            'enabled' => true,
            'frequency' => 'weekly',
            'enabled_checks' => ['security_headers'], // cookie_flags excluded
        ]);
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        (new ScanRunner([$this->check('security_headers'), $this->check('cookie_flags')]))
            ->run(new SiteTarget($site->id, $site->primary_url), $scan);

        $keys = $scan->findings()->pluck('check_key')->all();
        $this->assertContains('security_headers', $keys);
        $this->assertNotContains('cookie_flags', $keys);
    }

    public function test_runner_with_no_profile_runs_all_checks(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://shop.test']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']); // enabled_checks null
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        (new ScanRunner([$this->check('security_headers'), $this->check('cookie_flags')]))
            ->run(new SiteTarget($site->id, $site->primary_url), $scan);

        $this->assertEqualsCanonicalizing(
            ['security_headers', 'cookie_flags'],
            $scan->findings()->pluck('check_key')->all(),
        );
    }
}
