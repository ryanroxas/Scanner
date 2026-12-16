<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanReportMailTest extends TestCase
{
    use RefreshDatabase;

    private function scanWith(string $status, array $findings): Scan
    {
        $site = Site::create(['name' => 'Acme Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $site->scans()->create(['trigger' => 'scheduled', 'status' => $status, 'finished_at' => now(), 'summary_counts' => []]);
        foreach ($findings as $i => $f) {
            $scan->findings()->create([
                'site_id' => $site->id,
                'check_key' => $f['check_key'] ?? 'security_headers',
                'severity' => $f['severity'],
                'title' => $f['title'],
                'detail' => [],
                'fingerprint' => "fp-{$i}",
                'first_seen_at' => now(),
            ]);
        }

        return $scan;
    }

    public function test_findings_mail_subject_and_content(): void
    {
        $scan = $this->scanWith('completed', [
            ['severity' => 'high', 'title' => 'Missing CSP header', 'check_key' => 'security_headers'],
        ]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('High findings — Acme Shop');
        $rendered = $mail->render();
        $this->assertStringContainsString('Missing CSP header', $rendered);
        $this->assertStringContainsString('Content-Security-Policy', $rendered); // remediation line
        $this->assertStringContainsStringIgnoringCase('not assessed', $rendered); // coverage footer
    }

    public function test_clean_mail_subject(): void
    {
        $scan = $this->scanWith('completed', []);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('All clear ✓ — Acme Shop');
        $this->assertStringContainsStringIgnoringCase('all clear', $mail->render());
    }

    public function test_failed_mail_subject(): void
    {
        $scan = $this->scanWith('failed', [
            ['severity' => 'error', 'title' => 'Scan failed — target unreachable', 'check_key' => 'scan'],
        ]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('Scan could not complete — Acme Shop');
    }

    public function test_hostile_finding_title_is_escaped_not_rendered_as_html(): void
    {
        $scan = $this->scanWith('completed', [
            ['severity' => 'high', 'title' => '<script>alert(1)</script>', 'check_key' => 'security_headers'],
        ]);
        $rendered = (new ScanReportMail((new ReportBuilder)->build($scan)))->render();

        // Raw script tag must never survive into the email HTML.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $rendered);
        // It renders as escaped, inert text instead.
        $this->assertStringContainsString('&lt;script&gt;', $rendered);
    }

    public function test_only_error_findings_subject(): void
    {
        $scan = $this->scanWith('completed_with_errors', [
            ['severity' => 'error', 'title' => 'Check security_headers failed', 'check_key' => 'security_headers'],
        ]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('Scan completed with errors — Acme Shop');
    }

    public function test_code_profile_without_repository_mail_is_not_all_clear(): void
    {
        $scan = $this->scanWith('completed', []);
        $scan->site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'code']);
        $scan->update(['checks_run' => []]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan->fresh()));

        $mail->assertHasSubject('Code checks skipped — Acme Shop');
        $rendered = $mail->render();
        $this->assertStringContainsString('Code checks skipped: no repository configured', $rendered);
        $this->assertStringNotContainsStringIgnoringCase('all clear', $rendered);
    }
}
