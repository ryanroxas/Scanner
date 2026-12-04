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
use RuntimeException;
use Tests\TestCase;

class ScanRunnerTest extends TestCase
{
    use RefreshDatabase;

    private function target(Site $site): SiteTarget
    {
        return new SiteTarget($site->id, $site->primary_url);
    }

    public function test_persists_findings_and_marks_completed(): void
    {
        $site = Site::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check
        {
            public function key(): string
            {
                return 'demo';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return true;
            }

            public function run(SiteTarget $t): array
            {
                return [new FindingData('demo', Severity::High, 'Bad thing', ['x' => 1], 'bad')];
            }
        };

        $runner = new ScanRunner([$check]);
        $runner->run($this->target($site), $scan);

        $scan->refresh();
        $this->assertSame('completed', $scan->status);
        $this->assertNotNull($scan->finished_at);
        $this->assertSame(['high' => 1], $scan->summary_counts);
        $this->assertDatabaseHas('findings', ['check_key' => 'demo', 'title' => 'Bad thing']);
    }

    public function test_isolates_check_failures_and_marks_completed_with_errors(): void
    {
        $site = Site::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $ok = new class implements Check
        {
            public function key(): string
            {
                return 'ok';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return true;
            }

            public function run(SiteTarget $t): array
            {
                return [new FindingData('ok', Severity::Low, 'Minor', [], 'minor')];
            }
        };
        $boom = new class implements Check
        {
            public function key(): string
            {
                return 'boom';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return true;
            }

            public function run(SiteTarget $t): array
            {
                throw new RuntimeException('kaboom');
            }
        };

        (new ScanRunner([$ok, $boom]))->run($this->target($site), $scan);

        $scan->refresh();
        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertDatabaseHas('findings', ['check_key' => 'ok']);
        $this->assertDatabaseHas('findings', ['check_key' => 'boom', 'severity' => 'error']);
    }

    public function test_isolates_applies_to_failures_and_still_runs_remaining_checks(): void
    {
        $site = Site::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $boomApplies = new class implements Check
        {
            public function key(): string
            {
                return 'boom_applies';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                throw new RuntimeException('applies boom');
            }

            public function run(SiteTarget $t): array
            {
                return [];
            }
        };
        $ok = new class implements Check
        {
            public function key(): string
            {
                return 'ok';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return true;
            }

            public function run(SiteTarget $t): array
            {
                return [new FindingData('ok', Severity::Low, 'Minor', [], 'minor')];
            }
        };

        (new ScanRunner([$boomApplies, $ok]))->run($this->target($site), $scan);

        $scan->refresh();
        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertDatabaseHas('findings', ['check_key' => 'boom_applies', 'severity' => 'error']);
        $this->assertDatabaseHas('findings', ['check_key' => 'ok']);
    }

    public function test_skips_checks_that_do_not_apply(): void
    {
        $site = Site::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $skip = new class implements Check
        {
            public function key(): string
            {
                return 'skip';
            }

            public function appliesTo(SiteTarget $t): bool
            {
                return false;
            }

            public function run(SiteTarget $t): array
            {
                throw new RuntimeException('should not run');
            }
        };

        (new ScanRunner([$skip]))->run($this->target($site), $scan);

        $scan->refresh();
        $this->assertSame('completed', $scan->status);
        $this->assertSame(0, $scan->findings()->count());
    }
}
