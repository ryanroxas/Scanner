# Scanner Scheduling & Dispatch (Phase 6) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make scans run automatically on each store's schedule and on-demand through one identical queued code path, with jittered batched dispatch and a tested outbound rate-limiter seam so the fleet never self-DDoSes at ≥10k stores.

**Architecture:** A per-minute `DispatchDueScansJob` selects due stores (`enabled AND next_due_at <= now()`, chunked), bumps each store's `next_due_at` by its frequency at dispatch time, and dispatches a jittered `ScanStoreJob` per store. `ScanStoreJob` (ShouldQueue) wraps the existing `ScanStore::execute()` for per-store isolation + retry, uses `WithoutOverlapping` to prevent concurrent duplicate scans, and its `failed()` records a `failed` scan + error finding (fail-loud). On-demand reuses the same job via `scanner:scan --queue`. A small `OutboundRateLimiter` seam is consulted by `Prober` per request, keyed by host. Everything is driver-agnostic (runs on the `database`/`sync` queue for dev/test with `Bus::fake`); Horizon + Redis are a documented ops step, not built here.

**Tech Stack:** PHP 8.4, Laravel 13, PHPUnit 12, SQLite in-memory for feature tests, `Bus::fake`/`Queue::fake`/`Http::fake` and frozen time (no Redis, no live network in tests). Reuses the existing `ScanStore`, `ScanRunner`, `Prober`, `StoreScanSetting`, `AdvisorySyncCommand`.

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** `declare(strict_types=1);` in every module file.
- **All module code under `App\Scanner\`.** New scheduling/dispatch code under `App\Scanner\Scheduling\`. Reuse existing `App\Scanner\ScanStore`, `ScanRunner`, `Prober`, `App\Models\{Store,Scan,StoreScanSetting,Finding}`, `App\Scanner\Severity` — do NOT duplicate them.
- **One identical code path.** Scheduled and on-demand scans BOTH go through `ScanStoreJob` (differing only by `trigger`). No parallel scan-execution logic.
- **Driver-agnostic, defer Horizon.** Nothing here requires Redis. Use Laravel's queue/scheduler abstractions; jobs dispatch to a named `scans` queue that works on the `database` driver. Horizon supervisors + Redis connection are a documented ops step, NOT code in this plan.
- **Fail loud, never a silent gap.** `ScanStoreJob::failed()` marks the scan `failed` and writes a "Scan failed — <reason>" error finding. A store's job failure never blocks other stores. `next_due_at` is bumped at dispatch time so a late/failed run is never re-dispatched within its window.
- **Never drop a security request silently.** The rate limiter smooths bursts with bounded backpressure; it never drops an outbound request (dropping could cause a false "clean").
- **Backward compatible.** Adding the rate-limiter to `Prober` must keep the existing `new Prober` unit tests green — the limiter is an optional (nullable) constructor dependency, injected by the container in production and absent (no-op) when `Prober` is constructed directly.
- **PSR-12 (Pint).** Before each commit run `./vendor/bin/pint app/Scanner app/Console config routes` AND `./vendor/bin/pint tests`, then verify `./vendor/bin/pint --test`. The preset drops parens from zero-arg `new` (write `new DispatchDueScansJob` not `new DispatchDueScansJob()` in test code). Test helper methods must not be named `run()`.

## File Structure

- `app/Scanner/Scheduling/Frequency.php` — enum `daily|weekly|monthly`; `next(CarbonInterface): CarbonInterface`; `fromString(?string): self` (unknown → Weekly).
- `app/Scanner/Scheduling/ScanStoreJob.php` — ShouldQueue wrapper around `ScanStore::execute`, `WithoutOverlapping`, `failed()`.
- `app/Scanner/Scheduling/DispatchDueScansJob.php` — ShouldQueue; selects due settings, bumps `next_due_at`, dispatches jittered `ScanStoreJob`s.
- `app/Scanner/Scheduling/OutboundRateLimiter.php` — per-host throttle backed by the `RateLimiter` facade.
- `app/Scanner/Prober.php` — MODIFY: consult the (optional) `OutboundRateLimiter` before each request.
- `app/Models/StoreScanSetting.php` — MODIFY: add `store()` belongsTo relation.
- `app/Console/Commands/ScanStoreCommand.php` — MODIFY: add `--queue` to dispatch `ScanStoreJob`.
- `app/Scanner/ScannerServiceProvider.php` — MODIFY: bind `Prober` to inject the rate limiter.
- `config/scanner.php` — MODIFY: add `jitter_window_seconds` and `rate_limit` config.
- `routes/console.php` — MODIFY: schedule `DispatchDueScansJob` (per-minute) and `scanner:advisory-sync` (daily).
- `database/migrations/2026_07_12_000001_index_store_scan_settings_due.php` — index `(enabled, next_due_at)`.

---

### Task 1: Frequency enum + due-query index migration

**Files:**
- Create: `app/Scanner/Scheduling/Frequency.php`
- Create: `database/migrations/2026_07_12_000001_index_store_scan_settings_due.php`
- Test: `tests/Unit/Scanner/Scheduling/FrequencyTest.php`

**Interfaces:**
- Produces: `App\Scanner\Scheduling\Frequency` enum, cases `Daily='daily'`, `Weekly='weekly'`, `Monthly='monthly'`; `next(\Carbon\CarbonInterface $from): \Carbon\CarbonInterface` returns `$from` advanced by one period (copy, non-mutating); static `fromString(?string $value): self` maps the string value, defaulting to `Weekly` for null/unknown.
- Produces: a migration adding a composite index named `store_scan_settings_enabled_next_due_at_index` on `(enabled, next_due_at)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Scheduling/FrequencyTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Scheduling;

use App\Scanner\Scheduling\Frequency;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class FrequencyTest extends TestCase
{
    public function test_next_advances_by_one_period(): void
    {
        $from = Carbon::parse('2026-07-12 09:00:00');

        $this->assertEquals('2026-07-13 09:00:00', Frequency::Daily->next($from)->toDateTimeString());
        $this->assertEquals('2026-07-19 09:00:00', Frequency::Weekly->next($from)->toDateTimeString());
        $this->assertEquals('2026-08-12 09:00:00', Frequency::Monthly->next($from)->toDateTimeString());
    }

    public function test_next_does_not_mutate_the_input(): void
    {
        $from = Carbon::parse('2026-07-12 09:00:00');
        Frequency::Daily->next($from);
        $this->assertEquals('2026-07-12 09:00:00', $from->toDateTimeString());
    }

    public function test_from_string_maps_known_and_defaults_unknown_to_weekly(): void
    {
        $this->assertSame(Frequency::Daily, Frequency::fromString('daily'));
        $this->assertSame(Frequency::Monthly, Frequency::fromString('monthly'));
        $this->assertSame(Frequency::Weekly, Frequency::fromString(null));
        $this->assertSame(Frequency::Weekly, Frequency::fromString('fortnightly'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Scheduling/FrequencyTest.php`
Expected: FAIL — `Class "App\Scanner\Scheduling\Frequency" not found`.

- [ ] **Step 3: Create the enum and migration**

Create `app/Scanner/Scheduling/Frequency.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use Carbon\CarbonInterface;

enum Frequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function next(CarbonInterface $from): CarbonInterface
    {
        return match ($this) {
            self::Daily => $from->copy()->addDay(),
            self::Weekly => $from->copy()->addWeek(),
            self::Monthly => $from->copy()->addMonth(),
        };
    }

    public static function fromString(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Weekly;
    }
}
```

Create `database/migrations/2026_07_12_000001_index_store_scan_settings_due.php`:
```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_scan_settings', function (Blueprint $table) {
            $table->index(['enabled', 'next_due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('store_scan_settings', function (Blueprint $table) {
            $table->dropIndex(['enabled', 'next_due_at']);
        });
    }
};
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Scheduling/FrequencyTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Confirm the migration applies cleanly**

Run: `php artisan migrate:fresh 2>&1 | tail -5`
Expected: all migrations run without error (the new index migration included).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner database tests
git add -A
git commit -m "feat: add Frequency enum + store_scan_settings due-query index"
```

---

### Task 2: ScanStoreJob (queued per-store scan wrapper)

**Files:**
- Create: `app/Scanner/Scheduling/ScanStoreJob.php`
- Test: `tests/Feature/Scanner/Scheduling/ScanStoreJobTest.php`

**Interfaces:**
- Consumes: `App\Models\Store`, `App\Models\Scan`, `App\Scanner\ScanStore` (`execute(Store, string $trigger): Scan`), `App\Scanner\Severity`.
- Produces: `App\Scanner\Scheduling\ScanStoreJob implements ShouldQueue` — `__construct(Store $store, string $trigger = 'scheduled')`; uses `Queueable` (gives `SerializesModels`, so `$store` is stored by id and re-fetched) and dispatches to the `scans` queue via `onQueue('scans')` in the constructor. `public int $tries = 3;` `public int $backoff = 60;`. `middleware(): array` returns `[new WithoutOverlapping($this->store->id)]`. `handle(ScanStore $scanStore): void` calls `$scanStore->execute($this->store, $this->trigger)`. `failed(?Throwable $e): void` creates a `Scan` for the store with `status='failed'`, `trigger=$this->trigger`, `error=$e?->getMessage()`, `finished_at=now()`, and a `Finding` on it (`check_key='scan'`, `severity=Severity::Error`, title `"Scan failed — {$reason}"`, `fingerprint=sha1("scan|{$store->primary_url}|failed")`, `first_seen_at=now()`).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Scheduling/ScanStoreJobTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\ScanStore;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ScanStoreJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_runs_scanstore_with_the_job_trigger(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        // Fake ScanStore so the job's orchestration is tested without the real check suite / network.
        $fake = new class extends ScanStore
        {
            public ?Store $seenStore = null;

            public ?string $seenTrigger = null;

            public function __construct() {}

            public function execute(Store $store, string $trigger = 'on_demand'): Scan
            {
                $this->seenStore = $store;
                $this->seenTrigger = $trigger;

                return $store->scans()->create(['trigger' => $trigger, 'status' => 'completed']);
            }
        };

        (new ScanStoreJob($store, 'scheduled'))->handle($fake);

        $this->assertSame($store->id, $fake->seenStore->id);
        $this->assertSame('scheduled', $fake->seenTrigger);
        $this->assertDatabaseHas('scans', ['store_id' => $store->id, 'trigger' => 'scheduled', 'status' => 'completed']);
    }

    public function test_failed_records_a_failed_scan_and_error_finding(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        (new ScanStoreJob($store, 'scheduled'))->failed(new RuntimeException('target unreachable'));

        $this->assertDatabaseHas('scans', ['store_id' => $store->id, 'status' => 'failed', 'error' => 'target unreachable']);

        $scan = Scan::where('store_id', $store->id)->where('status', 'failed')->firstOrFail();
        $this->assertDatabaseHas('findings', [
            'scan_id' => $scan->id,
            'check_key' => 'scan',
            'severity' => 'error',
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/ScanStoreJobTest.php`
Expected: FAIL — `Class "App\Scanner\Scheduling\ScanStoreJob" not found`.

- [ ] **Step 3: Write ScanStoreJob**

Create `app/Scanner/Scheduling/ScanStoreJob.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use App\Models\Store;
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
        return [new WithoutOverlapping((string) $this->store->id)];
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
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/ScanStoreJobTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add ScanStoreJob (isolated, retryable, fail-loud per-store scan)"
```

---

### Task 3: On-demand dispatch via `scanner:scan --queue`

**Files:**
- Modify: `app/Console/Commands/ScanStoreCommand.php`
- Test: `tests/Feature/Scanner/Scheduling/OnDemandDispatchTest.php`

**Interfaces:**
- Consumes: `ScanStoreJob`, `App\Models\Store`, existing `ScanStore`.
- Produces: `scanner:scan {store} {--queue}` — with `--queue`, dispatch `ScanStoreJob($store, 'on_demand')` and print a "queued" message, returning SUCCESS without running synchronously. Without `--queue`, behavior is unchanged (synchronous `ScanStore::execute`, prints the findings table).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Scheduling/OnDemandDispatchTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Store;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OnDemandDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_queue_flag_dispatches_scan_store_job_as_on_demand(): void
    {
        Queue::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);

        $this->artisan('scanner:scan', ['store' => $store->id, '--queue' => true])
            ->assertSuccessful();

        Queue::assertPushed(ScanStoreJob::class, function (ScanStoreJob $job) use ($store) {
            return $job->store->id === $store->id && $job->trigger === 'on_demand';
        });
    }

    public function test_missing_store_with_queue_flag_fails_without_dispatch(): void
    {
        Queue::fake();

        $this->artisan('scanner:scan', ['store' => 999999, '--queue' => true])
            ->assertFailed();

        Queue::assertNothingPushed();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/OnDemandDispatchTest.php`
Expected: FAIL — the `--queue` option does not exist / job not pushed.

- [ ] **Step 3: Modify ScanStoreCommand**

Edit `app/Console/Commands/ScanStoreCommand.php`. Change the signature line to add the option and add the queue branch after the null-store guard. The updated file:
```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Store;
use App\Scanner\ScanStore;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Console\Command;

class ScanStoreCommand extends Command
{
    protected $signature = 'scanner:scan {store : the store id to scan} {--queue : dispatch the scan to the queue instead of running it now}';

    protected $description = 'Run a passive security scan against a single store on-demand';

    public function handle(ScanStore $scanStore): int
    {
        $store = Store::find($this->argument('store'));

        if ($store === null) {
            $this->error("Store {$this->argument('store')} not found.");

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            ScanStoreJob::dispatch($store, 'on_demand');
            $this->info("Queued a background scan for {$store->name} ({$store->primary_url}).");

            return self::SUCCESS;
        }

        $this->info("Scanning {$store->name} ({$store->primary_url})...");
        $scan = $scanStore->execute($store);

        $findings = $scan->findings()->get();

        $rows = $findings
            ->sortByDesc(fn ($f) => $f->severity->rank())
            ->map(fn ($f) => [$f->severity->value, $f->check_key, $f->title])
            ->values()
            ->all();

        $this->table(['Severity', 'Check', 'Finding'], $rows);
        $this->info("Status: {$scan->status} | ".$findings->count().' finding(s)');

        return self::SUCCESS;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/OnDemandDispatchTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Console tests
git add -A
git commit -m "feat: add scanner:scan --queue to dispatch on-demand scans via ScanStoreJob"
```

---

### Task 4: DispatchDueScansJob (due selection + jittered batched dispatch)

**Files:**
- Create: `app/Scanner/Scheduling/DispatchDueScansJob.php`
- Modify: `app/Models/StoreScanSetting.php` (add `store()` relation)
- Test: `tests/Feature/Scanner/Scheduling/DispatchDueScansJobTest.php`

**Interfaces:**
- Consumes: `App\Models\StoreScanSetting`, `App\Models\Store`, `Frequency`, `ScanStoreJob`, `config('scanner.jitter_window_seconds')`.
- Produces: `App\Models\StoreScanSetting::store(): BelongsTo` (to `Store`).
- Produces: `App\Scanner\Scheduling\DispatchDueScansJob implements ShouldQueue` — `handle(): void`. Selects `StoreScanSetting` where `enabled = true AND next_due_at <= now()`, eager-loading `store`, iterated with `chunkById(500)`. For each due setting whose `store` exists: bump `next_due_at = Frequency::fromString($setting->frequency)->next(now())` and save; then `ScanStoreJob::dispatch($store, 'scheduled')->delay(now()->addSeconds(random_int(0, max(0, (int) config('scanner.jitter_window_seconds')))))`. A setting with a `null` store is skipped (no crash).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Scheduling/DispatchDueScansJobTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Models\Store;
use App\Models\StoreScanSetting;
use App\Scanner\Scheduling\DispatchDueScansJob;
use App\Scanner\Scheduling\ScanStoreJob;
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
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/DispatchDueScansJobTest.php`
Expected: FAIL — `Class "App\Scanner\Scheduling\DispatchDueScansJob" not found`.

- [ ] **Step 3: Add the store() relation and write the job**

Edit `app/Models/StoreScanSetting.php` — add the import and relation. The updated file:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreScanSetting extends Model
{
    protected $fillable = ['store_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source'];

    protected $casts = [
        'enabled' => 'boolean',
        'next_due_at' => 'datetime',
        'recipients' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
```

Create `app/Scanner/Scheduling/DispatchDueScansJob.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use App\Models\StoreScanSetting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class DispatchDueScansJob implements ShouldQueue
{
    use Queueable;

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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/DispatchDueScansJobTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner app/Models tests
git add -A
git commit -m "feat: add DispatchDueScansJob with jittered batched due-store dispatch"
```

---

### Task 5: OutboundRateLimiter + Prober wiring + config

**Files:**
- Create: `app/Scanner/Scheduling/OutboundRateLimiter.php`
- Modify: `config/scanner.php`, `app/Scanner/Prober.php`, `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Scheduling/OutboundRateLimiterTest.php`

**Interfaces:**
- Consumes: `Illuminate\Support\Facades\RateLimiter`, `config('scanner.rate_limit.*')`.
- Produces: `App\Scanner\Scheduling\OutboundRateLimiter` — `__construct(int $perHostPerMinute, int $maxWaitMicroseconds)`; `throttle(string $host): void` records a per-host hit in a 60-second window; if the host is over budget it waits up to `maxWaitMicroseconds` (bounded backpressure) and then proceeds — it never drops the request.
- Produces: `Prober::__construct(?OutboundRateLimiter $limiter = null)` — `fetch()` calls `$this->limiter?->throttle($host)` (host from `parse_url`) before the HTTP request. Existing `new Prober` (no arg) keeps working with no limiting.
- Produces: `ScannerServiceProvider` binds `Prober` to inject an `OutboundRateLimiter` built from config.
- Produces: `config/scanner.php` gains `jitter_window_seconds` and `rate_limit.{per_host_per_minute,max_wait_ms}`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Scheduling/OutboundRateLimiterTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Scanner\Scheduling\OutboundRateLimiter;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OutboundRateLimiterTest extends TestCase
{
    public function test_permits_up_to_budget_then_reports_over_budget(): void
    {
        // maxWait 0 → deterministic, never sleeps in the test.
        $limiter = new OutboundRateLimiter(perHostPerMinute: 3, maxWaitMicroseconds: 0);
        $key = 'scanner:outbound:'.sha1('shop.test');

        $limiter->throttle('shop.test');
        $limiter->throttle('shop.test');
        $this->assertFalse(RateLimiter::tooManyAttempts($key, 3), 'still under budget after 2 hits');

        $limiter->throttle('shop.test');
        $this->assertTrue(RateLimiter::tooManyAttempts($key, 3), 'over budget after 3 hits');
    }

    public function test_separate_hosts_have_independent_budgets(): void
    {
        $limiter = new OutboundRateLimiter(perHostPerMinute: 1, maxWaitMicroseconds: 0);

        $limiter->throttle('a.test');
        $limiter->throttle('a.test');

        $this->assertTrue(RateLimiter::tooManyAttempts('scanner:outbound:'.sha1('a.test'), 1));
        $this->assertFalse(RateLimiter::tooManyAttempts('scanner:outbound:'.sha1('b.test'), 1));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/OutboundRateLimiterTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write the limiter, config, and Prober wiring**

Create `app/Scanner/Scheduling/OutboundRateLimiter.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-host outbound throttle. Smooths bursts with bounded backpressure; it never
 * drops a request (dropping a probe could produce a false "clean"). Global budget
 * and aggressive tuning are an ops concern, deferred per the Phase 6 design.
 */
class OutboundRateLimiter
{
    public function __construct(
        private int $perHostPerMinute,
        private int $maxWaitMicroseconds,
    ) {}

    public function throttle(string $host): void
    {
        $key = 'scanner:outbound:'.sha1($host);

        if (RateLimiter::tooManyAttempts($key, $this->perHostPerMinute)) {
            $waitMicroseconds = min(RateLimiter::availableIn($key) * 1_000_000, $this->maxWaitMicroseconds);
            if ($waitMicroseconds > 0) {
                usleep($waitMicroseconds);
            }
        }

        RateLimiter::hit($key, 60);
    }
}
```

Edit `config/scanner.php` — add these entries inside the returned array (after the existing keys):
```php
    // Seconds over which scheduled scans are randomly spread to avoid a thundering herd.
    'jitter_window_seconds' => (int) env('SCANNER_JITTER_WINDOW', 600),

    // Outbound request throttle (per target host).
    'rate_limit' => [
        'per_host_per_minute' => (int) env('SCANNER_RATE_LIMIT_PER_HOST', 120),
        'max_wait_ms' => (int) env('SCANNER_RATE_LIMIT_MAX_WAIT_MS', 1000),
    ],
```

Edit `app/Scanner/Prober.php` — inject the optional limiter and consult it. The updated file:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Scheduling\OutboundRateLimiter;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Prober
{
    public function __construct(private ?OutboundRateLimiter $limiter = null) {}

    public function fetch(string $url): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->limiter?->throttle($host);

        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')])
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => true])
            ->get($url);
    }
}
```

Edit `app/Scanner/ScannerServiceProvider.php` — add the import and bind `Prober` to inject the limiter. Add to the imports:
```php
use App\Scanner\Scheduling\OutboundRateLimiter;
```
Add inside `register()` (alongside the existing bindings):
```php
        // Outbound throttle: inject the rate limiter into the Prober used by checks.
        $this->app->bind(Prober::class, fn () => new Prober(new OutboundRateLimiter(
            (int) config('scanner.rate_limit.per_host_per_minute'),
            (int) config('scanner.rate_limit.max_wait_ms') * 1000,
        )));
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/OutboundRateLimiterTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Confirm existing Prober-based check tests still pass**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks`
Expected: PASS — the `new Prober` unit tests are unaffected (null limiter = no throttling).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner config tests
git add -A
git commit -m "feat: add OutboundRateLimiter seam and wire it into the Prober"
```

---

### Task 6: Scheduler registration + full-suite green + Horizon ops note

**Files:**
- Modify: `routes/console.php`
- Test: `tests/Feature/Scanner/Scheduling/ScheduleRegistrationTest.php`

**Interfaces:**
- Consumes: `DispatchDueScansJob`, the existing `scanner:advisory-sync` command, `Illuminate\Support\Facades\Schedule`.
- Produces: a per-minute schedule entry for `DispatchDueScansJob` (with `withoutOverlapping()`), and a daily schedule entry for the `scanner:advisory-sync` command.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Scheduling/ScheduleRegistrationTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleRegistrationTest extends TestCase
{
    public function test_dispatch_and_advisory_sync_are_scheduled(): void
    {
        // Running schedule:list forces the console kernel to load routes/console.php,
        // which populates the shared Schedule singleton we then inspect.
        $this->artisan('schedule:list')->assertSuccessful();

        $events = collect(app(Schedule::class)->events());

        $dispatch = $events->first(
            fn ($e) => str_contains((string) $e->getSummaryForDisplay(), 'DispatchDueScansJob'),
        );
        $this->assertNotNull($dispatch, 'DispatchDueScansJob should be scheduled');
        $this->assertSame('* * * * *', $dispatch->expression);

        $sync = $events->first(
            fn ($e) => str_contains((string) $e->command, 'scanner:advisory-sync'),
        );
        $this->assertNotNull($sync, 'scanner:advisory-sync should be scheduled');
        $this->assertSame('0 0 * * *', $sync->expression);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/ScheduleRegistrationTest.php`
Expected: FAIL — no matching scheduled events.

- [ ] **Step 3: Register the schedule**

Edit `routes/console.php` — add the imports and schedule entries below the existing `inspire` command. The updated file:
```php
<?php

use App\Scanner\Scheduling\DispatchDueScansJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dispatch due per-store scans every minute (jittered inside the job).
Schedule::job(new DispatchDueScansJob)->everyMinute()->withoutOverlapping();

// Refresh the shared advisory cache daily (own cadence, independent of scan volume).
Schedule::command('scanner:advisory-sync')->daily();
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Scheduling/ScheduleRegistrationTest.php`
Expected: PASS (1 test).

- [ ] **Step 5: Run the full suite**

Run: `./vendor/bin/phpunit`
Expected: PASS — all prior tests (Plans 1–3, 75) plus every Phase 6 test added in Tasks 1–6.

- [ ] **Step 6: Add a deploy note for the deferred Horizon/Redis runtime**

Create `docs/scanner-ops.md` capturing the deferred production runtime:
```markdown
# Scanner — Operations Notes

## Queue & scheduler runtime (Phase 6 deferred items)

The dispatch/scheduling logic is driver-agnostic and runs on any Laravel queue
driver. For production at scale:

- Set `QUEUE_CONNECTION=redis` and run **Laravel Horizon** (`composer require laravel/horizon`,
  `php artisan horizon`) to get worker concurrency, autoscaling by queue depth, and a dashboard.
- Run the scheduler on a single node: `* * * * * php artisan schedule:run`.
- Dedicated queues: per-store scans dispatch to the `scans` queue; give it its own
  Horizon supervisor so advisory sync / mail never starve scans.
- Tune outbound throttle via `SCANNER_RATE_LIMIT_PER_HOST`, `SCANNER_RATE_LIMIT_MAX_WAIT_MS`,
  and the dispatch spread via `SCANNER_JITTER_WINDOW`.
- A global (cross-host) outbound budget is not yet enforced — add it alongside the
  per-host limiter when needed.
```

- [ ] **Step 7: Commit**

```bash
./vendor/bin/pint app/Scanner routes tests
git add -A
git commit -m "feat: schedule DispatchDueScansJob + advisory sync; document Horizon ops"
```

---

## Self-Review

**Spec coverage (against `2026-07-12-scanner-scheduling-dispatch-design.md`):**
- §3.1 `ScanStoreJob` (isolation, retry, WithoutOverlapping, fail-loud `failed()`) → Task 2. ✔
- §3.2 `DispatchDueScansJob` (chunked due-selection, dispatch-time `next_due_at` bump, jittered batch) → Task 4. ✔
- §3.3 `OutboundRateLimiter` seam consulted by `Prober`, per-host, generous default, bounded backpressure, never drops → Task 5. ✔
- §3.4 Scheduler registration (`DispatchDueScansJob` per-minute, `AdvisorySyncJob`/command daily) → Task 6. Scheduled via the **command** `scanner:advisory-sync` because the job's `handle(iterable $sources, …)` is not container-resolvable. ✔
- §3.5 `Frequency` mapping (unknown → weekly) → Task 1. ✔
- §3.6 On-demand via `scanner:scan --queue`, same job, `trigger=on_demand` → Task 3. ✔
- §3.7 `store_scan_settings (enabled, next_due_at)` index → Task 1. ✔
- §5 Error handling (per-job isolation, `failed()` → failed scan + error finding, bump-before-dispatch, `withoutOverlapping`) → Tasks 2, 4, 6. ✔
- §2 Driver-agnostic / defer Horizon → no Redis dependency added; ops note in Task 6. ✔

**Placeholder scan:** No TBD/TODO; every code and test step is complete and runnable. ✔

**Type consistency:** `ScanStoreJob(Store $store, string $trigger)` with public `$store`/`$trigger` used identically in Tasks 2, 3, 4 (and asserted via `$job->store->id`/`$job->trigger`). `Frequency::fromString(?string)` + `next(CarbonInterface)` used in Tasks 1 and 4. `OutboundRateLimiter(int $perHostPerMinute, int $maxWaitMicroseconds)` constructed identically in the Task 5 test and the provider bind (the bind passes `max_wait_ms * 1000` microseconds). `Prober(?OutboundRateLimiter $limiter = null)` keeps the existing zero-arg construction valid. ✔

**Deferred to later plans (intentional):**
- Horizon supervisors + Redis connection, global cross-host outbound budget (ops; documented in Task 6's note).
- HTTP on-demand endpoint (control-plane UI).
- `ScanCompleted` event + report emails (Phase 7).
- Phase 5 (eCommerce/PCI checks) — deferred to the end of the build per the user's sequencing.
