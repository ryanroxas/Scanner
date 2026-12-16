<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use App\Models\Site;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\ScanSite;
use App\Scanner\Severity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class ScanSiteJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * Worker kill timeout; equals the overlap lock so a hung scan is killed by
     * the time its lock expires. Enforced only when the worker has pcntl.
     */
    public int $timeout;

    /**
     * A timed-out attempt goes straight to failed() (a failed scan is recorded
     * and reported) instead of being retried, so a scan that hangs is not
     * re-run up to $tries times on top of its abandoned "running" row.
     */
    public bool $failOnTimeout = true;

    public function __construct(
        public Site $site,
        public string $trigger = 'scheduled',
    ) {
        $this->timeout = (int) config('scanner.scan_lock_seconds', 900);
        $this->onQueue('scans');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->site->id))
                ->expireAfter((int) config('scanner.scan_lock_seconds', 900))
                ->releaseAfter($this->backoff),
        ];
    }

    public function handle(ScanSite $scanSite): void
    {
        $scanSite->execute($this->site, $this->trigger);
    }

    public function failed(?Throwable $e): void
    {
        $reason = $e?->getMessage() ?? 'unknown error';

        $scan = $this->site->scans()->create([
            'trigger' => $this->trigger,
            'status' => 'failed',
            'error' => $reason,
            'finished_at' => now(),
        ]);

        $scan->findings()->create([
            'site_id' => $this->site->id,
            'check_key' => 'scan',
            'severity' => Severity::Error,
            'title' => "Scan failed — {$reason}",
            'detail' => ['reason' => $reason],
            'fingerprint' => sha1("scan|{$this->site->primary_url}|failed"),
            'first_seen_at' => now(),
        ]);

        event(new ScanCompleted($scan));
    }
}
