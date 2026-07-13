<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Reporting\ScanReportMail;
use App\Scanner\Reporting\SendScanReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendScanReportTest extends TestCase
{
    use RefreshDatabase;

    private function scan(Store $store, string $status = 'completed'): Scan
    {
        return $store->scans()->create(['trigger' => 'scheduled', 'status' => $status, 'finished_at' => now(), 'summary_counts' => []]);
    }

    private function listener(): SendScanReport
    {
        return new SendScanReport(new ReportBuilder);
    }

    public function test_sends_to_owner_and_recipients_deduped_and_stamps_reported_at(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'recipients' => ['o@shop.test', 'ops@shop.test']]);
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));

        Mail::assertSent(ScanReportMail::class, function (ScanReportMail $mail) {
            return $mail->hasTo('o@shop.test') && $mail->hasTo('ops@shop.test');
        });
        Mail::assertSent(ScanReportMail::class, 1); // owner+recipient deduped to one send
        $this->assertNotNull($scan->fresh()->reported_at);
    }

    public function test_is_idempotent_does_not_resend(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));
        $this->listener()->handle(new ScanCompleted($scan->fresh()));

        Mail::assertSent(ScanReportMail::class, 1);
    }

    public function test_no_recipients_skips_send_but_stamps_and_logs(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']); // no owner_email, no settings
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));

        Mail::assertNothingSent();
        $this->assertNotNull($scan->fresh()->reported_at);
    }
}
