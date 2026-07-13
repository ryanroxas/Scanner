<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Store;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendScanReport implements ShouldQueue
{
    public string $queue = 'mail';

    public int $tries = 3;

    public function __construct(private ReportBuilder $builder) {}

    public function handle(ScanCompleted $event): void
    {
        $scan = $event->scan;

        if ($scan->reported_at !== null) {
            return;
        }

        $recipients = $this->recipients($scan->store);

        if ($recipients === []) {
            Log::warning('Scan report has no recipients; skipping send', [
                'scan_id' => $scan->id,
                'store_id' => $scan->store_id,
            ]);
            $scan->update(['reported_at' => now()]);

            return;
        }

        Mail::to($recipients)->send(new ScanReportMail($this->builder->build($scan)));

        $scan->update(['reported_at' => now()]);
    }

    /**
     * @return string[]
     */
    private function recipients(Store $store): array
    {
        $emails = [];

        if (is_string($store->owner_email) && $store->owner_email !== '') {
            $emails[] = $store->owner_email;
        }

        foreach ((array) ($store->settings?->recipients ?? []) as $recipient) {
            if (is_string($recipient) && $recipient !== '') {
                $emails[] = $recipient;
            }
        }

        return array_values(array_unique($emails));
    }
}
