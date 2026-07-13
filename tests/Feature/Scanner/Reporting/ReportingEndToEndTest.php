<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Store;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Reporting\ScanReportMail;
use App\Scanner\ScanRunner;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReportingEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private function fakeCheck(): Check
    {
        return new class implements Check
        {
            public function key(): string
            {
                return 'security_headers';
            }

            public function appliesTo(StoreTarget $target): bool
            {
                return true;
            }

            public function run(StoreTarget $target): array
            {
                return [new FindingData('security_headers', Severity::High, 'Missing CSP', [], 'csp')];
            }
        };
    }

    public function test_scanrunner_dispatches_scan_completed(): void
    {
        Event::fake([ScanCompleted::class]);
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'queued']);

        (new ScanRunner([$this->fakeCheck()]))->run(new StoreTarget($store->id, 'https://shop.test'), $scan);

        Event::assertDispatched(ScanCompleted::class, fn (ScanCompleted $e) => $e->scan->id === $scan->id);
    }

    public function test_completed_scan_emails_the_owner_end_to_end(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'queued']);

        (new ScanRunner([$this->fakeCheck()]))->run(new StoreTarget($store->id, 'https://shop.test'), $scan);

        Mail::assertSent(ScanReportMail::class, fn (ScanReportMail $mail) => $mail->hasTo('o@shop.test'));
        $this->assertNotNull($scan->fresh()->reported_at);
    }
}
