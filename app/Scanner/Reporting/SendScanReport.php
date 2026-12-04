<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Site;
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

        $recipients = $this->recipients($scan->site);

        if ($recipients === []) {
            Log::warning('Scan report has no recipients; skipping send', [
                'scan_id' => $scan->id,
                'site_id' => $scan->site_id,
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
    private function recipients(Site $site): array
    {
        $emails = [];

        if (is_string($site->owner_email) && $site->owner_email !== '') {
            $emails[] = $site->owner_email;
        }

        foreach ((array) ($site->settings?->recipients ?? []) as $recipient) {
            if (is_string($recipient) && $recipient !== '') {
                $emails[] = $recipient;
            }
        }

        return array_values(array_unique($emails));
    }
}
