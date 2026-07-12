<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Store;
use App\Models\StoreScanSetting;
use App\Scanner\Scheduling\DispatchDueScansJob;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class DispatchDueScansJobTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $name): Store
    {
        return Store::create(['name' => $name, 'primary_url' => 'https://'.$name.'.test']);
    }

    private function setting(Store $store, bool $enabled, ?string $dueAt, string $frequency = 'weekly'): StoreScanSetting
    {
        return StoreScanSetting::create([
            'store_id' => $store->id,
            'enabled' => $enabled,
            'frequency' => $frequency,
            'next_due_at' => $dueAt,
        ]);
    }

    public function test_dispatches_only_due_enabled_stores_and_bumps_next_due_at(): void
    {
        $this->freezeTime();
        Bus::fake();

        $due = $this->store('due');
        $this->setting($due, true, Carbon::now()->subMinute()->toDateTimeString(), 'daily');

        $future = $this->store('future');
        $this->setting($future, true, Carbon::now()->addDay()->toDateTimeString());

        $disabled = $this->store('disabled');
        $this->setting($disabled, false, Carbon::now()->subMinute()->toDateTimeString());

        (new DispatchDueScansJob)->handle();

        // Only the due+enabled store is dispatched, as a scheduled scan.
        Bus::assertDispatchedTimes(ScanStoreJob::class, 1);
        Bus::assertDispatched(ScanStoreJob::class, fn (ScanStoreJob $job) => $job->store->id === $due->id && $job->trigger === 'scheduled');

        // next_due_at bumped one day forward (daily frequency) from now.
        $this->assertEquals(
            Carbon::now()->addDay()->toDateTimeString(),
            $due->settings()->first()->next_due_at->toDateTimeString(),
        );

        // Untouched rows keep their next_due_at.
        $this->assertEquals(
            Carbon::now()->addDay()->toDateTimeString(),
            $future->settings()->first()->next_due_at->toDateTimeString(),
        );
    }

    public function test_null_next_due_at_is_not_due(): void
    {
        Bus::fake();
        $store = $this->store('nulldue');
        $this->setting($store, true, null);

        (new DispatchDueScansJob)->handle();

        Bus::assertNothingDispatched();
    }

    public function test_dispatcher_is_unique_to_prevent_concurrent_double_selection(): void
    {
        $job = new DispatchDueScansJob;

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame(300, $job->uniqueFor);
    }
}
