<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Reporting\ReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function site(): Site
    {
        return Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
    }

    private function completedScan(Site $site): Scan
    {
        return $site->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()]);
    }

    private function finding(Scan $scan, Site $site, string $fingerprint, string $severity = 'high', string $title = 'Issue', string $checkKey = 'security_headers'): void
    {
        $scan->findings()->create([
            'site_id' => $site->id,
            'check_key' => $checkKey,
            'severity' => $severity,
            'title' => $title,
            'detail' => [],
            'fingerprint' => $fingerprint,
            'first_seen_at' => now(),
        ]);
    }

    private function scanWithChecks(Site $site, ?array $checksRun): Scan
    {
        return $site->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now(), 'checks_run' => $checksRun]);
    }

    public function test_finding_not_resolved_when_its_check_did_not_run(): void
    {
        $site = $this->site();
        $prev = $this->completedScan($site);
        $this->finding($prev, $site, 'fp-code', title: 'Leaked key', checkKey: 'code_secrets');
        $current = $this->scanWithChecks($site, ['tls_config']);

        $this->assertSame([], (new ReportBuilder)->build($current)->resolvedFindings);
    }

    public function test_finding_not_resolved_when_its_check_errored(): void
    {
        $site = $this->site();
        $prev = $this->completedScan($site);
        $this->finding($prev, $site, 'fp-code', title: 'Leaked key', checkKey: 'code_secrets');
        $current = $this->scanWithChecks($site, ['code_secrets']);
        $this->finding($current, $site, 'fp-err', severity: 'error', title: 'Check failed', checkKey: 'code_secrets');

        $this->assertSame([], (new ReportBuilder)->build($current)->resolvedFindings);
    }

    public function test_finding_resolved_when_check_ran_cleanly(): void
    {
        $site = $this->site();
        $prev = $this->completedScan($site);
        $this->finding($prev, $site, 'fp-code', title: 'Leaked key', checkKey: 'code_secrets');
        $current = $this->scanWithChecks($site, ['code_secrets']);

        $this->assertSame(['Leaked key'], array_column((new ReportBuilder)->build($current)->resolvedFindings, 'title'));
    }

    public function test_legacy_null_checks_run_keeps_old_behaviour(): void
    {
        $site = $this->site();
        $prev = $this->completedScan($site);
        $this->finding($prev, $site, 'fp-code', title: 'Leaked key', checkKey: 'code_secrets');
        $current = $this->scanWithChecks($site, null);

        $this->assertSame(['Leaked key'], array_column((new ReportBuilder)->build($current)->resolvedFindings, 'title'));
    }

    public function test_diff_marks_new_still_open_and_resolved(): void
    {
        $site = $this->site();

        $prev = $this->completedScan($site);
        $this->finding($prev, $site, 'fp-shared', title: 'Shared');
        $this->finding($prev, $site, 'fp-gone', title: 'Gone');

        $current = $this->completedScan($site);
        $this->finding($current, $site, 'fp-shared', title: 'Shared');
        $this->finding($current, $site, 'fp-new', title: 'Brand New');

        $data = (new ReportBuilder)->build($current);

        $newTitles = array_column($data->newFindings, 'title');
        $resolvedTitles = array_column($data->resolvedFindings, 'title');

        $this->assertSame(['Brand New'], $newTitles);       // fp-new absent from prev
        $this->assertSame(['Gone'], $resolvedTitles);       // fp-gone absent from current
        $this->assertFalse($data->isClean);
        $this->assertSame('High', $data->worstSeverity);
    }

    public function test_groups_by_severity_in_rank_order_and_omits_empty(): void
    {
        $site = $this->site();
        $scan = $this->completedScan($site);
        $this->finding($scan, $site, 'a', severity: 'low', title: 'Low one');
        $this->finding($scan, $site, 'b', severity: 'critical', title: 'Crit one');

        $data = (new ReportBuilder)->build($scan);

        $this->assertSame(['critical', 'low'], array_keys($data->groupedFindings)); // rank order, medium/high omitted
        $this->assertSame('Critical', $data->worstSeverity);
    }

    public function test_clean_scan_has_no_findings_and_is_clean(): void
    {
        $site = $this->site();
        $scan = $this->completedScan($site);

        $data = (new ReportBuilder)->build($scan);

        $this->assertTrue($data->isClean);
        $this->assertNull($data->worstSeverity);
        $this->assertSame([], $data->newFindings);
    }

    public function test_advisory_staleness_flag(): void
    {
        $site = $this->site();
        $scan = $this->completedScan($site);

        // No advisories at all → stale.
        $this->assertTrue((new ReportBuilder)->build($scan)->advisoryStale);

        Advisory::create([
            'source' => 'osv', 'external_id' => 'X', 'ecosystem' => 'composer', 'package' => 'a/b',
            'affected_ranges' => [], 'fixed_versions' => [], 'severity' => 'high', 'cvss' => null,
            'summary' => 's', 'references' => [], 'synced_at' => now(),
        ]);
        $this->assertFalse((new ReportBuilder)->build($scan)->advisoryStale);
    }

    public function test_code_profile_without_repository_notes_skipped_checks_and_is_not_clean(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'code']);
        $scan = $this->scanWithChecks($site, []);

        $data = (new ReportBuilder)->build($scan);

        $this->assertSame(['Code checks skipped: no repository configured'], $data->notes);
        $this->assertFalse($data->isClean);
    }

    public function test_no_skipped_note_when_profile_has_no_code_checks_or_repo_is_set(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'standard']);
        $data = (new ReportBuilder)->build($this->scanWithChecks($site, ['tls_config']));
        $this->assertSame([], $data->notes);
        $this->assertTrue($data->isClean);

        $repoSite = Site::create(['name' => 'R', 'primary_url' => 'https://r.test', 'repo_url' => 'https://github.com/acme/app.git']);
        $repoSite->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'code']);
        $data = (new ReportBuilder)->build($this->scanWithChecks($repoSite->fresh(), ['code_secrets']));
        $this->assertSame([], $data->notes);
        $this->assertTrue($data->isClean);
    }

    public function test_opportunistic_profiles_without_repository_stay_clean_with_no_note(): void
    {
        foreach (['full', 'everything'] as $template) {
            $site = Site::create(['name' => $template, 'primary_url' => "https://{$template}.test"]);
            $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => $template]);
            $data = (new ReportBuilder)->build($this->scanWithChecks($site->fresh(), ['tls_config']));

            $this->assertSame([], $data->notes, $template);
            $this->assertTrue($data->isClean, $template);
        }

        $site = Site::create(['name' => 'custom-all', 'primary_url' => 'https://custom-all.test']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'custom', 'enabled_checks' => null]);
        $data = (new ReportBuilder)->build($this->scanWithChecks($site->fresh(), ['tls_config']));
        $this->assertSame([], $data->notes);
        $this->assertTrue($data->isClean);
    }

    public function test_custom_profile_with_an_explicit_code_check_and_no_repository_notes_skipped_checks(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'custom', 'enabled_checks' => ['tls_config', 'code_secrets']]);
        $data = (new ReportBuilder)->build($this->scanWithChecks($site->fresh(), ['tls_config']));

        $this->assertSame([ReportBuilder::CODE_SKIPPED_NOTE], $data->notes);
        $this->assertFalse($data->isClean);
    }
}
