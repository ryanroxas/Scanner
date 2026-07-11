<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Models\Scan;
use App\Scanner\Contracts\Check;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScanRunner
{
    /** @var Check[] */
    private array $checks;

    /**
     * @param  iterable<Check>  $checks
     */
    public function __construct(iterable $checks)
    {
        $this->checks = is_array($checks) ? $checks : iterator_to_array($checks);
    }

    public function run(StoreTarget $target, Scan $scan): Scan
    {
        $scan->update(['status' => 'running', 'started_at' => now()]);

        $hadError = false;
        $counts = [];

        foreach ($this->checks as $check) {
            if (! $check->appliesTo($target)) {
                continue;
            }

            try {
                $results = $check->run($target);
            } catch (Throwable $e) {
                $hadError = true;
                Log::warning('Scanner check failed', ['check' => $check->key(), 'error' => $e->getMessage()]);
                $results = [new FindingData(
                    $check->key(),
                    Severity::Error,
                    "Check {$check->key()} failed",
                    ['exception' => $e->getMessage()],
                    'check_error',
                )];
            }

            foreach ($results as $finding) {
                $this->persist($target, $scan, $finding);
                $counts[$finding->severity->value] = ($counts[$finding->severity->value] ?? 0) + 1;
            }
        }

        $scan->update([
            'status' => $hadError ? 'completed_with_errors' : 'completed',
            'finished_at' => now(),
            'summary_counts' => $counts,
        ]);

        return $scan;
    }

    private function persist(StoreTarget $target, Scan $scan, FindingData $f): void
    {
        $scan->findings()->create([
            'store_id' => $target->storeId,
            'check_key' => $f->checkKey,
            'severity' => $f->severity,
            'title' => $f->title,
            'detail' => $f->detail,
            'fingerprint' => sha1($f->checkKey.'|'.$target->url.'|'.$f->identity),
            'first_seen_at' => now(),
        ]);
    }
}
