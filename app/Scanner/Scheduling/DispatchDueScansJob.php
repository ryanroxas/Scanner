<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use App\Models\StoreScanSetting;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class DispatchDueScansJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Only one dispatcher runs at a time; the unique lock self-expires after this
    // many seconds so a hard worker death can't wedge dispatch permanently.
    public int $uniqueFor = 300;

    public function handle(): void
    {
        $window = max(0, (int) config('scanner.jitter_window_seconds'));

        StoreScanSetting::query()
            ->where('enabled', true)
            ->whereNotNull('next_due_at')
            ->where('next_due_at', '<=', Carbon::now())
            ->with('store')
            ->chunkById(500, function ($settings) use ($window) {
                foreach ($settings as $setting) {
                    $store = $setting->store;
                    if ($store === null) {
                        continue;
                    }

                    $setting->update([
                        'next_due_at' => Frequency::fromString($setting->frequency)->next(Carbon::now()),
                    ]);

                    ScanStoreJob::dispatch($store, 'scheduled')
                        ->delay(Carbon::now()->addSeconds(random_int(0, $window)));
                }
            });
    }
}
