# Scanner MVP — Foundations & Passive Check Engine — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build a working, testable passive security scanner that can be run on-demand against one store and persists prioritized findings.

**Architecture:** A native Laravel module (`app/Scanner/`) with two clean seams — a `Check` interface (each check is an isolated class) and a `ScanRunner` that only orchestrates checks, never making network calls itself. Checks fetch targets through an injectable `Prober` (HTTP) or `CertificateFetcher` (TLS), both fakeable, so every check is deterministically unit-testable with no live network. This plan implements the foundations (5 tables, models, config), the engine, and the first tranche of Tier 1 passive checks, wired to an artisan on-demand command.

**Tech Stack:** PHP 8.4 (Laravel 13's recommended runtime; PHP 8.5 exists but the framework ecosystem isn't fully ready as of 2026-07), Laravel 13.x, PHPUnit 12 (ships with Laravel 13), SQLite in-memory for tests, Laravel HTTP client (`Http::fake()` for check tests). Pin nothing below these floors so the project stays on supported, updatable versions.

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** Use `declare(strict_types=1);` in all module files.
- **Passive only.** Checks may issue GET/HEAD requests a normal browser would; NO payloads, NO auth attempts, NO writes to the target. A reviewer must reject any check that sends anything intrusive.
- **Fail loud, never a false clean.** A check that errors emits an `error`-severity finding; the scan is marked `completed_with_errors`. Never swallow an exception into a silent pass.
- **All module code under namespace `App\Scanner\`.** Eloquent models under `App\Models\`. This keeps the module copy-portable into the real control-plane later.
- **PSR-12 formatting.** Run `./vendor/bin/pint` before each commit.
- **Severity vocabulary is fixed:** `critical | high | medium | low | info | error` (see `App\Scanner\Severity`).

---

### Task 1: Scaffold Laravel app + scanner module skeleton

**Files:**
- Create: whole Laravel app in repo root (`/home/ryan/Claude/Scanner`)
- Create: `config/scanner.php`
- Create: `app/Scanner/Severity.php`
- Test: `tests/Unit/Scanner/SeverityTest.php`

**Interfaces:**
- Produces: `App\Scanner\Severity` enum (backed string) with cases `Critical, High, Medium, Low, Info, Error` and method `rank(): int` (Critical=5 … Info=1, Error=0) for sorting.

- [ ] **Step 1: Create the Laravel application into the repo**

Run (installs into the existing git repo without clobbering `.git`):
```bash
cd /home/ryan/Claude/Scanner
composer create-project laravel/laravel . "^13.0" --no-interaction
```
If composer refuses because the directory is non-empty, scaffold in a temp dir and move files in:
```bash
composer create-project laravel/laravel /tmp/laravel-scaffold "^13.0" --no-interaction
cp -a /tmp/laravel-scaffold/. /home/ryan/Claude/Scanner/ && rm -rf /tmp/laravel-scaffold
```
Confirm the runtime before proceeding: `php -v` must report 8.4.x and `composer show laravel/framework` must report 13.x.

- [ ] **Step 2: Configure the test database to SQLite in-memory**

Edit `phpunit.xml` — ensure these env lines are present and uncommented inside `<php>`:
```xml
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
```

- [ ] **Step 3: Write the failing test for Severity**

Create `tests/Unit/Scanner/SeverityTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner;

use App\Scanner\Severity;
use PHPUnit\Framework\TestCase;

class SeverityTest extends TestCase
{
    public function test_ranks_order_from_critical_high_to_error_low(): void
    {
        $this->assertGreaterThan(Severity::High->rank(), Severity::Critical->rank());
        $this->assertGreaterThan(Severity::Info->rank(), Severity::Low->rank());
        $this->assertSame(0, Severity::Error->rank());
    }

    public function test_backed_value_is_lowercase_string(): void
    {
        $this->assertSame('critical', Severity::Critical->value);
    }
}
```

- [ ] **Step 4: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/SeverityTest.php`
Expected: FAIL — `Class "App\Scanner\Severity" not found`.

- [ ] **Step 5: Create the config file and the Severity enum**

Create `config/scanner.php`:
```php
<?php

declare(strict_types=1);

return [
    // Max seconds any single HTTP probe may take.
    'http_timeout' => (int) env('SCANNER_HTTP_TIMEOUT', 10),

    // User-Agent presented to targets (identifies your own scanner).
    'user_agent' => env('SCANNER_USER_AGENT', 'StoreScanner/1.0 (+security)'),

    // Days-before-expiry threshold that triggers a TLS finding.
    'tls_expiry_warning_days' => (int) env('SCANNER_TLS_EXPIRY_DAYS', 14),
];
```

Create `app/Scanner/Severity.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

enum Severity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Info = 'info';
    case Error = 'error';

    public function rank(): int
    {
        return match ($this) {
            self::Critical => 5,
            self::High => 4,
            self::Medium => 3,
            self::Low => 2,
            self::Info => 1,
            self::Error => 0,
        };
    }
}
```

- [ ] **Step 6: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/SeverityTest.php`
Expected: PASS (2 tests).

- [ ] **Step 7: Commit**

```bash
./vendor/bin/pint app/Scanner config/scanner.php
git add -A
git commit -m "feat: scaffold Laravel app, scanner config, and Severity enum"
```

---

### Task 2: Migrations & Eloquent models (all 5 tables)

**Files:**
- Create: `database/migrations/2026_07_11_000001_create_store_scanner_tables.php`
- Create: `app/Models/Store.php`, `StoreScanSetting.php`, `Scan.php`, `Finding.php`, `Advisory.php`
- Test: `tests/Feature/Scanner/DataModelTest.php`

**Interfaces:**
- Produces: models `Store` (hasOne `settings`, hasMany `scans`), `StoreScanSetting`, `Scan` (belongsTo `store`, hasMany `findings`; casts `summary_counts` → array), `Finding` (belongsTo `scan`, `store`; casts `detail` → array; `severity` → `Severity` enum), `Advisory` (casts `affected_ranges`, `fixed_versions`, `references` → array).
- Produces: `scans.status` string values `queued|running|completed|completed_with_errors|failed`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/DataModelTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_scan_finding_relationships_and_casts(): void
    {
        $store = Store::create(['name' => 'Acme', 'primary_url' => 'https://acme.test', 'owner_email' => 'o@acme.test']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'manifest_source' => 'control_plane']);

        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'running']);
        $finding = $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'security_headers',
            'severity' => Severity::High,
            'title' => 'Missing HSTS',
            'detail' => ['header' => 'Strict-Transport-Security'],
            'fingerprint' => 'abc123',
        ]);

        $this->assertTrue($store->settings->enabled);
        $this->assertSame('weekly', $store->settings->frequency);
        $this->assertSame(Severity::High, $finding->fresh()->severity);
        $this->assertSame(['header' => 'Strict-Transport-Security'], $finding->fresh()->detail);
        $this->assertTrue($scan->findings->contains($finding));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/DataModelTest.php`
Expected: FAIL — `Class "App\Models\Store" not found`.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_07_11_000001_create_store_scanner_tables.php`:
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
        Schema::create('stores', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('primary_url');
            $t->string('owner_email')->nullable();
            $t->timestamps();
        });

        Schema::create('store_scan_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(true);
            $t->string('frequency')->default('weekly'); // daily|weekly|monthly
            $t->timestamp('next_due_at')->nullable();
            $t->json('recipients')->nullable();
            $t->string('manifest_source')->default('control_plane'); // control_plane|none
            $t->timestamps();
        });

        Schema::create('scans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('trigger'); // scheduled|on_demand
            $t->string('status')->default('queued');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->json('summary_counts')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });

        Schema::create('advisory_cache', function (Blueprint $t) {
            $t->id();
            $t->string('source');       // osv|github|nvd
            $t->string('external_id');  // CVE-…|GHSA-…|OSV id
            $t->string('ecosystem');    // composer|npm
            $t->string('package');
            $t->json('affected_ranges')->nullable();
            $t->json('fixed_versions')->nullable();
            $t->string('severity')->nullable();
            $t->string('cvss')->nullable();
            $t->text('summary')->nullable();
            $t->json('references')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['source', 'external_id', 'package']);
            $t->index(['ecosystem', 'package']);
        });

        Schema::create('findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('check_key');
            $t->string('severity');
            $t->string('title');
            $t->json('detail')->nullable();
            $t->foreignId('advisory_id')->nullable();
            $t->string('fingerprint');
            $t->timestamp('first_seen_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index('scan_id');
            $t->index('store_id');
            $t->index('fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('findings');
        Schema::dropIfExists('advisory_cache');
        Schema::dropIfExists('scans');
        Schema::dropIfExists('store_scan_settings');
        Schema::dropIfExists('stores');
    }
};
```

- [ ] **Step 4: Write the models**

Create `app/Models/Store.php`:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    protected $fillable = ['name', 'primary_url', 'owner_email'];

    public function settings(): HasOne
    {
        return $this->hasOne(StoreScanSetting::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }
}
```

Create `app/Models/StoreScanSetting.php`:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreScanSetting extends Model
{
    protected $fillable = ['store_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source'];

    protected $casts = [
        'enabled' => 'boolean',
        'next_due_at' => 'datetime',
        'recipients' => 'array',
    ];
}
```

Create `app/Models/Scan.php`:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scan extends Model
{
    protected $fillable = ['store_id', 'trigger', 'status', 'started_at', 'finished_at', 'summary_counts', 'error'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'summary_counts' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class);
    }
}
```

Create `app/Models/Finding.php`:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Scanner\Severity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Finding extends Model
{
    protected $fillable = [
        'scan_id', 'store_id', 'check_key', 'severity', 'title',
        'detail', 'advisory_id', 'fingerprint', 'first_seen_at', 'resolved_at',
    ];

    protected $casts = [
        'severity' => Severity::class,
        'detail' => 'array',
        'first_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
```

Create `app/Models/Advisory.php`:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Advisory extends Model
{
    protected $table = 'advisory_cache';

    protected $fillable = [
        'source', 'external_id', 'ecosystem', 'package', 'affected_ranges',
        'fixed_versions', 'severity', 'cvss', 'summary', 'references', 'synced_at',
    ];

    protected $casts = [
        'affected_ranges' => 'array',
        'fixed_versions' => 'array',
        'references' => 'array',
        'synced_at' => 'datetime',
    ];
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/DataModelTest.php`
Expected: PASS (1 test).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Models database/migrations
git add -A
git commit -m "feat: add scanner data model (5 tables + Eloquent models)"
```

---

### Task 3: Core value objects — StoreTarget, FindingData, Check interface

**Files:**
- Create: `app/Scanner/StoreTarget.php`, `app/Scanner/FindingData.php`, `app/Scanner/Contracts/Check.php`
- Test: `tests/Unit/Scanner/FindingDataTest.php`

**Interfaces:**
- Produces: `App\Scanner\StoreTarget` — `readonly` with `public int $storeId`, `public string $url`.
- Produces: `App\Scanner\FindingData` — `readonly` with `string $checkKey`, `Severity $severity`, `string $title`, `array $detail`, `string $identity` (stable per-issue discriminator used for fingerprinting).
- Produces: `App\Scanner\Contracts\Check` — `key(): string`, `appliesTo(StoreTarget $t): bool`, `run(StoreTarget $t): array` (returns `FindingData[]`).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/FindingDataTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use PHPUnit\Framework\TestCase;

class FindingDataTest extends TestCase
{
    public function test_holds_its_fields(): void
    {
        $f = new FindingData('security_headers', Severity::High, 'Missing HSTS', ['header' => 'HSTS'], 'hsts');

        $this->assertSame('security_headers', $f->checkKey);
        $this->assertSame(Severity::High, $f->severity);
        $this->assertSame('Missing HSTS', $f->title);
        $this->assertSame(['header' => 'HSTS'], $f->detail);
        $this->assertSame('hsts', $f->identity);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/FindingDataTest.php`
Expected: FAIL — `Class "App\Scanner\FindingData" not found`.

- [ ] **Step 3: Write the value objects and interface**

Create `app/Scanner/StoreTarget.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

final readonly class StoreTarget
{
    public function __construct(
        public int $storeId,
        public string $url,
    ) {}
}
```

Create `app/Scanner/FindingData.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

final readonly class FindingData
{
    /**
     * @param  array<string,mixed>  $detail
     */
    public function __construct(
        public string $checkKey,
        public Severity $severity,
        public string $title,
        public array $detail,
        public string $identity,
    ) {}
}
```

Create `app/Scanner/Contracts/Check.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Contracts;

use App\Scanner\FindingData;
use App\Scanner\StoreTarget;

interface Check
{
    public function key(): string;

    public function appliesTo(StoreTarget $target): bool;

    /**
     * @return FindingData[]
     */
    public function run(StoreTarget $target): array;
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/FindingDataTest.php`
Expected: PASS (1 test).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add StoreTarget, FindingData value objects and Check interface"
```

---

### Task 4: ScanRunner — orchestration, persistence & failure isolation

**Files:**
- Create: `app/Scanner/ScanRunner.php`
- Test: `tests/Feature/Scanner/ScanRunnerTest.php`

**Interfaces:**
- Consumes: `Check`, `StoreTarget`, `FindingData`, `Severity`, models `Scan`, `Finding`.
- Produces: `App\Scanner\ScanRunner` — constructor `__construct(iterable $checks)`; method `run(StoreTarget $target, Scan $scan): Scan`. Behavior:
  - Sets `scan.status='running'`, `started_at=now()`.
  - Runs each check whose `appliesTo()` is true; persists returned `FindingData` as `Finding` rows with `fingerprint = sha1(checkKey.'|'.url.'|'.identity)` and `first_seen_at=now()`.
  - A check that throws is caught → one `error`-severity `Finding` (`check_key`, title `"Check {key} failed"`, detail `['exception' => message]`) is written; other checks still run.
  - `status` becomes `completed` if no errors, else `completed_with_errors`; sets `finished_at` and `summary_counts` (map of severity→count).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/ScanRunnerTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\ScanRunner;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ScanRunnerTest extends TestCase
{
    use RefreshDatabase;

    private function target(Store $store): StoreTarget
    {
        return new StoreTarget($store->id, $store->primary_url);
    }

    public function test_persists_findings_and_marks_completed(): void
    {
        $store = Store::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check {
            public function key(): string { return 'demo'; }
            public function appliesTo(StoreTarget $t): bool { return true; }
            public function run(StoreTarget $t): array {
                return [new FindingData('demo', Severity::High, 'Bad thing', ['x' => 1], 'bad')];
            }
        };

        $runner = new ScanRunner([$check]);
        $runner->run($this->target($store), $scan);

        $scan->refresh();
        $this->assertSame('completed', $scan->status);
        $this->assertNotNull($scan->finished_at);
        $this->assertSame(['high' => 1], $scan->summary_counts);
        $this->assertDatabaseHas('findings', ['check_key' => 'demo', 'title' => 'Bad thing']);
    }

    public function test_isolates_check_failures_and_marks_completed_with_errors(): void
    {
        $store = Store::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $ok = new class implements Check {
            public function key(): string { return 'ok'; }
            public function appliesTo(StoreTarget $t): bool { return true; }
            public function run(StoreTarget $t): array {
                return [new FindingData('ok', Severity::Low, 'Minor', [], 'minor')];
            }
        };
        $boom = new class implements Check {
            public function key(): string { return 'boom'; }
            public function appliesTo(StoreTarget $t): bool { return true; }
            public function run(StoreTarget $t): array { throw new RuntimeException('kaboom'); }
        };

        (new ScanRunner([$ok, $boom]))->run($this->target($store), $scan);

        $scan->refresh();
        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertDatabaseHas('findings', ['check_key' => 'ok']);
        $this->assertDatabaseHas('findings', ['check_key' => 'boom', 'severity' => 'error']);
    }

    public function test_skips_checks_that_do_not_apply(): void
    {
        $store = Store::create(['name' => 'A', 'primary_url' => 'https://a.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $skip = new class implements Check {
            public function key(): string { return 'skip'; }
            public function appliesTo(StoreTarget $t): bool { return false; }
            public function run(StoreTarget $t): array { throw new RuntimeException('should not run'); }
        };

        (new ScanRunner([$skip]))->run($this->target($store), $scan);

        $scan->refresh();
        $this->assertSame('completed', $scan->status);
        $this->assertSame(0, $scan->findings()->count());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanRunnerTest.php`
Expected: FAIL — `Class "App\Scanner\ScanRunner" not found`.

- [ ] **Step 3: Write ScanRunner**

Create `app/Scanner/ScanRunner.php`:
```php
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanRunnerTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add ScanRunner with persistence and failure isolation"
```

---

### Task 5: Prober (HTTP seam) + SecurityHeadersCheck

**Files:**
- Create: `app/Scanner/Prober.php`
- Create: `app/Scanner/Checks/SecurityHeadersCheck.php`
- Test: `tests/Unit/Scanner/Checks/SecurityHeadersCheckTest.php`

**Interfaces:**
- Consumes: `Check`, `StoreTarget`, `FindingData`, `Severity`, config `scanner.http_timeout`, `scanner.user_agent`.
- Produces: `App\Scanner\Prober` — `fetch(string $url): \Illuminate\Http\Client\Response` (GET, follows redirects, applies timeout + UA). Uses the `Http` facade so tests fake it.
- Produces: `App\Scanner\Checks\SecurityHeadersCheck implements Check` — `key()='security_headers'`, `appliesTo()=true`. Emits a `FindingData` per missing/weak header among: `Strict-Transport-Security` (High), `Content-Security-Policy` (High), `X-Frame-Options`/`frame-ancestors` (Medium), `X-Content-Type-Options: nosniff` (Low), `Referrer-Policy` (Low). Constructor `__construct(private Prober $prober)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Checks/SecurityHeadersCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\SecurityHeadersCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHeadersCheckTest extends TestCase
{
    private function run(array $headers): array
    {
        Http::fake(['*' => Http::response('ok', 200, $headers)]);
        $check = new SecurityHeadersCheck(new Prober());

        return $check->run(new StoreTarget(1, 'https://a.test'));
    }

    public function test_flags_all_missing_headers(): void
    {
        $findings = $this->run([]); // no security headers at all
        $keys = array_map(fn ($f) => $f->identity, $findings);

        $this->assertContains('hsts', $keys);
        $this->assertContains('csp', $keys);
        $this->assertContains('x_frame_options', $keys);
        $this->assertContains('x_content_type_options', $keys);
        $this->assertContains('referrer_policy', $keys);
    }

    public function test_hsts_is_high_severity(): void
    {
        $findings = $this->run([]);
        $hsts = collect($findings)->firstWhere('identity', 'hsts');

        $this->assertSame(Severity::High, $hsts->severity);
    }

    public function test_no_findings_when_all_headers_present(): void
    {
        $findings = $this->run([
            'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
            'Content-Security-Policy' => "default-src 'self'",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);

        $this->assertSame([], $findings);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/SecurityHeadersCheckTest.php`
Expected: FAIL — `Class "App\Scanner\Prober" not found`.

- [ ] **Step 3: Write Prober and SecurityHeadersCheck**

Create `app/Scanner/Prober.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Prober
{
    public function fetch(string $url): Response
    {
        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')])
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => true])
            ->get($url);
    }
}
```

Create `app/Scanner/Checks/SecurityHeadersCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class SecurityHeadersCheck implements Check
{
    public function __construct(private Prober $prober) {}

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
        $response = $this->prober->fetch($target->url);
        $findings = [];

        $checks = [
            ['hsts', 'Strict-Transport-Security', Severity::High, 'Missing HSTS header'],
            ['csp', 'Content-Security-Policy', Severity::High, 'Missing Content-Security-Policy header'],
            ['x_frame_options', 'X-Frame-Options', Severity::Medium, 'Missing clickjacking protection (X-Frame-Options)'],
            ['x_content_type_options', 'X-Content-Type-Options', Severity::Low, 'Missing X-Content-Type-Options: nosniff'],
            ['referrer_policy', 'Referrer-Policy', Severity::Low, 'Missing Referrer-Policy header'],
        ];

        foreach ($checks as [$identity, $header, $severity, $title]) {
            if ($response->header($header) === '') {
                $findings[] = new FindingData($this->key(), $severity, $title, ['header' => $header], $identity);
            }
        }

        return $findings;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/SecurityHeadersCheckTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add Prober HTTP seam and SecurityHeadersCheck"
```

---

### Task 6: CookieFlagsCheck

**Files:**
- Create: `app/Scanner/Checks/CookieFlagsCheck.php`
- Test: `tests/Unit/Scanner/Checks/CookieFlagsCheckTest.php`

**Interfaces:**
- Consumes: `Prober`, `Check`, `FindingData`, `Severity`, `StoreTarget`.
- Produces: `App\Scanner\Checks\CookieFlagsCheck implements Check` — `key()='cookie_flags'`. Reads `Set-Cookie` headers; for each cookie missing `Secure`, `HttpOnly`, or `SameSite`, emits a `Medium` `FindingData` with `identity = "{cookieName}:{flag}"`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Checks/CookieFlagsCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\CookieFlagsCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CookieFlagsCheckTest extends TestCase
{
    private function run(array $setCookies): array
    {
        Http::fake(['*' => Http::response('ok', 200, ['Set-Cookie' => $setCookies])]);

        return (new CookieFlagsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));
    }

    public function test_flags_missing_flags_on_insecure_cookie(): void
    {
        $findings = $this->run(['session=abc; Path=/']);
        $ids = array_map(fn ($f) => $f->identity, $findings);

        $this->assertContains('session:Secure', $ids);
        $this->assertContains('session:HttpOnly', $ids);
        $this->assertContains('session:SameSite', $ids);
    }

    public function test_no_findings_for_fully_flagged_cookie(): void
    {
        $findings = $this->run(['session=abc; Path=/; Secure; HttpOnly; SameSite=Lax']);

        $this->assertSame([], $findings);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/CookieFlagsCheckTest.php`
Expected: FAIL — `Class "App\Scanner\Checks\CookieFlagsCheck" not found`.

- [ ] **Step 3: Write CookieFlagsCheck**

Create `app/Scanner/Checks/CookieFlagsCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class CookieFlagsCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'cookie_flags';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $response = $this->prober->fetch($target->url);

        // Set-Cookie can appear multiple times; normalise to an array of header lines.
        $cookies = $response->getHeader('Set-Cookie');
        $findings = [];

        foreach ($cookies as $line) {
            $name = trim(explode('=', $line, 2)[0]);
            foreach (['Secure', 'HttpOnly', 'SameSite'] as $flag) {
                if (stripos($line, $flag) === false) {
                    $findings[] = new FindingData(
                        $this->key(),
                        Severity::Medium,
                        "Cookie {$name} missing {$flag} flag",
                        ['cookie' => $name, 'flag' => $flag],
                        "{$name}:{$flag}",
                    );
                }
            }
        }

        return $findings;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/CookieFlagsCheckTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add CookieFlagsCheck"
```

---

### Task 7: ExposedPathsCheck

**Files:**
- Create: `app/Scanner/Checks/ExposedPathsCheck.php`
- Test: `tests/Unit/Scanner/Checks/ExposedPathsCheckTest.php`

**Interfaces:**
- Consumes: `Prober`, `Check`, `FindingData`, `Severity`, `StoreTarget`.
- Produces: `App\Scanner\Checks\ExposedPathsCheck implements Check` — `key()='exposed_paths'`. For each sensitive path (`.env`, `.git/HEAD`, `.svn/entries`, `storage/logs/laravel.log`, `composer.lock`, `phpinfo.php`), GETs `rtrim(url,'/').'/'.path`; if HTTP 200 AND body doesn't look like an HTML error page, emits a finding. `.env` and `.git/HEAD` are `Critical`; the rest `High`. `identity = path`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Checks/ExposedPathsCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\ExposedPathsCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExposedPathsCheckTest extends TestCase
{
    public function test_flags_exposed_env_as_critical(): void
    {
        Http::fake([
            'https://a.test/.env' => Http::response("APP_KEY=base64:xxx\nDB_PASSWORD=secret", 200),
            '*' => Http::response('Not Found', 404),
        ]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));
        $env = collect($findings)->firstWhere('identity', '.env');

        $this->assertNotNull($env);
        $this->assertSame(Severity::Critical, $env->severity);
    }

    public function test_no_findings_when_everything_404s(): void
    {
        Http::fake(['*' => Http::response('Not Found', 404)]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }

    public function test_ignores_html_soft_404_returned_with_200(): void
    {
        Http::fake(['*' => Http::response('<html><body>Page not found</body></html>', 200)]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/ExposedPathsCheckTest.php`
Expected: FAIL — `Class "App\Scanner\Checks\ExposedPathsCheck" not found`.

- [ ] **Step 3: Write ExposedPathsCheck**

Create `app/Scanner/Checks/ExposedPathsCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class ExposedPathsCheck implements Check
{
    /** @var array<string,Severity> */
    private const PATHS = [
        '.env' => Severity::Critical,
        '.git/HEAD' => Severity::Critical,
        '.svn/entries' => Severity::High,
        'storage/logs/laravel.log' => Severity::High,
        'composer.lock' => Severity::High,
        'phpinfo.php' => Severity::High,
    ];

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'exposed_paths';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $base = rtrim($target->url, '/');
        $findings = [];

        foreach (self::PATHS as $path => $severity) {
            $response = $this->prober->fetch("{$base}/{$path}");

            if ($response->status() === 200 && ! $this->looksLikeHtmlErrorPage($response->body())) {
                $findings[] = new FindingData(
                    $this->key(),
                    $severity,
                    "Sensitive path publicly accessible: /{$path}",
                    ['path' => $path, 'status' => 200],
                    $path,
                );
            }
        }

        return $findings;
    }

    private function looksLikeHtmlErrorPage(string $body): bool
    {
        return str_contains(strtolower($body), '<html')
            && str_contains(strtolower($body), 'not found');
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/ExposedPathsCheckTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add ExposedPathsCheck"
```

---

### Task 8: TlsConfigCheck with injectable CertificateFetcher

**Files:**
- Create: `app/Scanner/Tls/CertificateInfo.php`, `app/Scanner/Tls/CertificateFetcher.php` (interface), `app/Scanner/Tls/SocketCertificateFetcher.php` (real impl)
- Create: `app/Scanner/Checks/TlsConfigCheck.php`
- Test: `tests/Unit/Scanner/Checks/TlsConfigCheckTest.php`

**Interfaces:**
- Produces: `App\Scanner\Tls\CertificateInfo` — `readonly` with `\DateTimeImmutable $notAfter`, `string $commonName`.
- Produces: `App\Scanner\Tls\CertificateFetcher` interface — `fetch(string $host, int $port = 443): CertificateInfo` (throws on connection failure).
- Produces: `App\Scanner\Tls\SocketCertificateFetcher implements CertificateFetcher` — real impl via `stream_socket_client` + `openssl_x509_parse`.
- Produces: `App\Scanner\Checks\TlsConfigCheck implements Check` — `key()='tls_config'`, `appliesTo()` true only for `https://` URLs. Emits `Critical` if cert already expired (`identity='expired'`), `High` if it expires within `scanner.tls_expiry_warning_days` (`identity='expiring'`). Constructor `__construct(private CertificateFetcher $fetcher)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Checks/TlsConfigCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\CertificateInfo;
use DateTimeImmutable;
use Tests\TestCase;

class TlsConfigCheckTest extends TestCase
{
    private function fetcherReturning(DateTimeImmutable $notAfter): CertificateFetcher
    {
        return new class($notAfter) implements CertificateFetcher {
            public function __construct(private DateTimeImmutable $notAfter) {}
            public function fetch(string $host, int $port = 443): CertificateInfo
            {
                return new CertificateInfo($this->notAfter, $host);
            }
        };
    }

    public function test_flags_expired_certificate_as_critical(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('-1 day')));
        $findings = $check->run(new StoreTarget(1, 'https://a.test'));

        $expired = collect($findings)->firstWhere('identity', 'expired');
        $this->assertNotNull($expired);
        $this->assertSame(Severity::Critical, $expired->severity);
    }

    public function test_flags_soon_expiring_certificate_as_high(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+3 days')));
        $findings = $check->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame('expiring', $findings[0]->identity);
        $this->assertSame(Severity::High, $findings[0]->severity);
    }

    public function test_no_findings_for_healthy_certificate(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('+90 days')));
        $this->assertSame([], $check->run(new StoreTarget(1, 'https://a.test')));
    }

    public function test_skips_non_https_targets(): void
    {
        $check = new TlsConfigCheck($this->fetcherReturning(new DateTimeImmutable('-1 day')));
        $this->assertFalse($check->appliesTo(new StoreTarget(1, 'http://a.test')));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/TlsConfigCheckTest.php`
Expected: FAIL — `Interface "App\Scanner\Tls\CertificateFetcher" not found`.

- [ ] **Step 3: Write the TLS classes and check**

Create `app/Scanner/Tls/CertificateInfo.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

use DateTimeImmutable;

final readonly class CertificateInfo
{
    public function __construct(
        public DateTimeImmutable $notAfter,
        public string $commonName,
    ) {}
}
```

Create `app/Scanner/Tls/CertificateFetcher.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

interface CertificateFetcher
{
    public function fetch(string $host, int $port = 443): CertificateInfo;
}
```

Create `app/Scanner/Tls/SocketCertificateFetcher.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

use DateTimeImmutable;
use RuntimeException;

class SocketCertificateFetcher implements CertificateFetcher
{
    public function fetch(string $host, int $port = 443): CertificateInfo
    {
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false]]);
        $client = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            (float) config('scanner.http_timeout', 10),
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($client === false) {
            throw new RuntimeException("TLS connect to {$host}:{$port} failed: {$errstr}");
        }

        $params = stream_context_get_params($client);
        fclose($client);

        $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate']);
        $notAfter = (new DateTimeImmutable())->setTimestamp((int) $cert['validTo_time_t']);

        return new CertificateInfo($notAfter, $cert['subject']['CN'] ?? $host);
    }
}
```

Create `app/Scanner/Checks/TlsConfigCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Tls\CertificateFetcher;
use DateTimeImmutable;

class TlsConfigCheck implements Check
{
    public function __construct(private CertificateFetcher $fetcher) {}

    public function key(): string
    {
        return 'tls_config';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return str_starts_with(strtolower($target->url), 'https://');
    }

    public function run(StoreTarget $target): array
    {
        $host = (string) parse_url($target->url, PHP_URL_HOST);
        $cert = $this->fetcher->fetch($host);
        $now = new DateTimeImmutable();

        if ($cert->notAfter < $now) {
            return [new FindingData(
                $this->key(),
                Severity::Critical,
                'TLS certificate has expired',
                ['not_after' => $cert->notAfter->format(DATE_ATOM)],
                'expired',
            )];
        }

        $warningDays = (int) config('scanner.tls_expiry_warning_days', 14);
        if ($cert->notAfter < $now->modify("+{$warningDays} days")) {
            return [new FindingData(
                $this->key(),
                Severity::High,
                'TLS certificate expires soon',
                ['not_after' => $cert->notAfter->format(DATE_ATOM)],
                'expiring',
            )];
        }

        return [];
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/TlsConfigCheckTest.php`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add TlsConfigCheck with injectable CertificateFetcher"
```

---

### Task 9: Wire checks as tagged services + ScanStore action

**Files:**
- Create: `app/Scanner/ScannerServiceProvider.php`
- Modify: `bootstrap/providers.php` (register the provider)
- Create: `app/Scanner/ScanStore.php`
- Test: `tests/Feature/Scanner/ScanStoreTest.php`

**Interfaces:**
- Consumes: all check classes, `ScanRunner`, `CertificateFetcher`→`SocketCertificateFetcher` binding.
- Produces: service-container tag `scanner.checks` holding all `Check` implementations; `ScanRunner` resolved with those checks.
- Produces: `App\Scanner\ScanStore` — `__construct(private ScanRunner $runner)`; `execute(Store $store, string $trigger = 'on_demand'): Scan` — creates a `Scan` row, builds `StoreTarget` from `store->primary_url`, runs it, returns the completed `Scan`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/ScanStoreTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use App\Scanner\ScanStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScanStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanning_a_store_persists_a_completed_scan_with_findings(): void
    {
        // Target with no security headers and an exposed .env → guaranteed findings.
        Http::fake([
            'https://vuln.test/.env' => Http::response('APP_KEY=secret', 200),
            '*' => Http::response('ok', 200),
        ]);

        $store = Store::create(['name' => 'Vuln', 'primary_url' => 'https://vuln.test']);

        $scan = app(ScanStore::class)->execute($store);

        $this->assertContains($scan->status, ['completed', 'completed_with_errors']);
        $this->assertGreaterThan(0, $scan->findings()->count());
        $this->assertDatabaseHas('findings', ['store_id' => $store->id, 'check_key' => 'security_headers']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanStoreTest.php`
Expected: FAIL — `Target class [App\Scanner\ScanStore] does not exist` or unresolved `ScanRunner`.

- [ ] **Step 3: Write the service provider, binding, and ScanStore**

Create `app/Scanner/ScannerServiceProvider.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Checks\CookieFlagsCheck;
use App\Scanner\Checks\ExposedPathsCheck;
use App\Scanner\Checks\SecurityHeadersCheck;
use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\SocketCertificateFetcher;
use Illuminate\Support\ServiceProvider;

class ScannerServiceProvider extends ServiceProvider
{
    /** Every Check implementation registered with the scanner. */
    private const CHECKS = [
        TlsConfigCheck::class,
        SecurityHeadersCheck::class,
        CookieFlagsCheck::class,
        ExposedPathsCheck::class,
    ];

    public function register(): void
    {
        $this->app->bind(CertificateFetcher::class, SocketCertificateFetcher::class);

        $this->app->tag(self::CHECKS, 'scanner.checks');

        $this->app->bind(ScanRunner::class, function ($app) {
            return new ScanRunner($app->tagged('scanner.checks'));
        });
    }
}
```

Modify `bootstrap/providers.php` — add the provider to the returned array:
```php
<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Scanner\ScannerServiceProvider::class,
];
```

Create `app/Scanner/ScanStore.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Models\Scan;
use App\Models\Store;

class ScanStore
{
    public function __construct(private ScanRunner $runner) {}

    public function execute(Store $store, string $trigger = 'on_demand'): Scan
    {
        $scan = $store->scans()->create(['trigger' => $trigger, 'status' => 'queued']);
        $target = new StoreTarget($store->id, $store->primary_url);

        return $this->runner->run($target, $scan);
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanStoreTest.php`
Expected: PASS (1 test).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner bootstrap/providers.php
git add -A
git commit -m "feat: wire checks as tagged services and add ScanStore action"
```

---

### Task 10: On-demand artisan command + full-suite green

**Files:**
- Create: `app/Console/Commands/ScanStoreCommand.php`
- Test: `tests/Feature/Scanner/ScanStoreCommandTest.php`

**Interfaces:**
- Consumes: `ScanStore`, `Store`.
- Produces: artisan command `scanner:scan {store : store id}` — resolves the store, calls `ScanStore::execute`, prints a severity-sorted table of findings and the final status; exit code `0` on `completed`/`completed_with_errors`, `1` if the store is not found.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/ScanStoreCommandTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScanStoreCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_scans_and_reports_findings(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $store = Store::create(['name' => 'Vuln', 'primary_url' => 'https://vuln.test']);

        $this->artisan('scanner:scan', ['store' => $store->id])
            ->assertExitCode(0)
            ->expectsOutputToContain('security_headers');
    }

    public function test_command_fails_for_unknown_store(): void
    {
        $this->artisan('scanner:scan', ['store' => 999])->assertExitCode(1);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanStoreCommandTest.php`
Expected: FAIL — command `scanner:scan` not registered.

- [ ] **Step 3: Write the command**

Create `app/Console/Commands/ScanStoreCommand.php`:
```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Store;
use App\Scanner\ScanStore;
use Illuminate\Console\Command;

class ScanStoreCommand extends Command
{
    protected $signature = 'scanner:scan {store : the store id to scan}';

    protected $description = 'Run a passive security scan against a single store on-demand';

    public function handle(ScanStore $scanStore): int
    {
        $store = Store::find($this->argument('store'));

        if ($store === null) {
            $this->error("Store {$this->argument('store')} not found.");

            return self::FAILURE;
        }

        $this->info("Scanning {$store->name} ({$store->primary_url})...");
        $scan = $scanStore->execute($store);

        $rows = $scan->findings()
            ->get()
            ->sortByDesc(fn ($f) => $f->severity->rank())
            ->map(fn ($f) => [$f->severity->value, $f->check_key, $f->title])
            ->values()
            ->all();

        $this->table(['Severity', 'Check', 'Finding'], $rows);
        $this->info("Status: {$scan->status} | ".$scan->findings()->count().' finding(s)');

        return self::SUCCESS;
    }
}
```

- [ ] **Step 4: Run the whole suite to verify everything passes**

Run: `./vendor/bin/phpunit`
Expected: PASS — all tests from Tasks 1–10 green.

- [ ] **Step 5: Manual smoke test (optional but recommended)**

```bash
php artisan migrate
php artisan tinker --execute="App\Models\Store::create(['name'=>'Demo','primary_url'=>'https://example.com']);"
php artisan scanner:scan 1
```
Expected: a printed findings table and a final status line.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Console
git add -A
git commit -m "feat: add scanner:scan on-demand command"
```

---

## Self-Review

**Spec coverage (against `2026-07-11-ecommerce-security-scanner-design.md`):**
- §3 architecture (Check/AdvisorySource seams, runner orchestrates only) → Tasks 3, 4, 9. *AdvisorySource seam is Plan 2.*
- §5 data model (all 5 tables) → Task 2 (all tables created now; `advisory_cache` populated in Plan 2).
- §6 Tier 1 checks → Tasks 5–8 implement `tls_config`, `security_headers`, `cookie_flags`, `exposed_paths`. **Remaining Tier 1** (`hsts` depth, `mixed_content`, `https_redirect`, `cross_origin_policies`, `cors_misconfig`, `header_info_leak`, `debug_mode`, `directory_listing`, `dangerous_methods`, `admin_exposure`, `default_files`, `email_auth`, `dns_hygiene`) follow the identical `Check` pattern and are scheduled as a Plan 1b continuation (same structure, new classes + tests). *Noted, not silently dropped.*
- §10 fail-loud error handling → Task 4 (isolation + `completed_with_errors` + error findings). ✔
- §11 testing (each check unit-tested with fixtures, runner integration test) → every task is TDD. ✔
- Tiers 2/3/4, advisory sync, scheduling, reporting → explicitly deferred to Plans 2–6 (see roadmap in the plan handoff).

**Placeholder scan:** No TBD/TODO; every code step contains complete, runnable code. ✔

**Type consistency:** `FindingData(checkKey, severity, title, detail, identity)` used identically in Tasks 5–8; `Check::run(): FindingData[]` consistent; `ScanRunner(iterable $checks)` matches the tagged-services binding in Task 9; `ScanStore::execute(Store, string): Scan` matches the command in Task 10. ✔

**Coverage gap intentionally carried:** remaining Tier 1 checks (Plan 1b) and Tiers 2–3 (Plans 2–4). This is the honest scope of the MVP: a runnable passive scanner covering the four highest-value check families end-to-end.
