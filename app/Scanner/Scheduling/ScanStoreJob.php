<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use App\Models\Store;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\ScanStore;
use App\Scanner\Severity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class ScanStoreJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public Store $store,
        public string $trigger = 'scheduled',
    ) {
        $this->onQueue('scans');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->store->id))
                ->expireAfter((int) config('scanner.scan_lock_seconds', 600))
                ->releaseAfter($this->backoff),
        ];
    }

    public function handle(ScanStore $scanStore): void
    {
        $scanStore->execute($this->store, $this->trigger);
    }

    public function failed(?Throwable $e): void
    {
        $reason = $e?->getMessage() ?? 'unknown error';

        $scan = $this->store->scans()->create([
            'trigger' => $this->trigger,
            'status' => 'failed',
            'error' => $reason,
            'finished_at' => now(),
        ]);

        $scan->findings()->create([
            'store_id' => $this->store->id,
            'check_key' => 'scan',
            'severity' => Severity::Error,
            'title' => "Scan failed — {$reason}",
            'detail' => ['reason' => $reason],
            'fingerprint' => sha1("scan|{$this->store->primary_url}|failed"),
            'first_seen_at' => now(),
        ]);

        event(new ScanCompleted($scan));
    }
}
