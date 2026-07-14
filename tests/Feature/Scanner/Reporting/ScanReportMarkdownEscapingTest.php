<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A finding title carries attacker-controlled text: PaymentPageCheck builds it from
 * the script src of a checkout page that may already be compromised. Blade's {{ }}
 * escapes HTML, but the mail is rendered through CommonMark, so markdown link syntax
 * would otherwise survive into the operator's report as a live link.
 */
class ScanReportMarkdownEscapingTest extends TestCase
{
    use RefreshDatabase;

    private function scanWithTitle(string $title): Scan
    {
        $store = Store::create(['name' => 'Acme Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now(), 'summary_counts' => []]);
        $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_script_inventory',
            'severity' => 'info',
            'title' => $title,
            'detail' => [],
            'fingerprint' => 'fp-1',
            'first_seen_at' => now(),
        ]);

        return $scan;
    }

    public function test_markdown_link_in_a_finding_title_is_not_rendered_as_a_link(): void
    {
        $scan = $this->scanWithTitle(
            'Third-party script on checkout: https://x/[URGENT: verify your account](https://evil.example/phish).js'
        );

        $rendered = (new ScanReportMail((new ReportBuilder)->build($scan)))->render();

        $this->assertStringNotContainsString('href="https://evil.example/phish"', $rendered);
    }

    public function test_markdown_image_in_a_finding_title_is_not_rendered_as_an_image(): void
    {
        $scan = $this->scanWithTitle('Third-party script on checkout: https://x/![](https://evil.example/pixel.png).js');

        $rendered = (new ScanReportMail((new ReportBuilder)->build($scan)))->render();

        $this->assertStringNotContainsString('src="https://evil.example/pixel.png"', $rendered);
    }
}
