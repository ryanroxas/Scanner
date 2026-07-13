# Scanner Reporting (Phase 7) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After every scan, email the store owner a professional report — branded "All clear ✓" when clean, or a severity-prioritized findings summary with plain-English remediation and a coverage-gap footer — via a queued, idempotent listener, without ever affecting the scan itself.

**Architecture:** `ScanRunner::run()` (and `ScanStoreJob::failed()`) dispatch a `ScanCompleted` event carrying the `Scan`. A queued `SendScanReport` listener (idempotent on a new `scans.reported_at` stamp) resolves recipients (`owner_email` + `StoreScanSetting.recipients`), builds a `ReportData` via a pure `ReportBuilder` — which computes the new/still-open/resolved diff by comparing this scan's finding fingerprints to the store's previous completed scan, groups findings by severity, flags advisory-cache staleness, and attaches the Tier-4 coverage-gap list — then sends a Markdown `ScanReportMail`. Per-check remediation comes from a static `Remediation` map with a generic fallback. The listener is wired with an explicit `Event::listen` in `ScannerServiceProvider::boot()`.

**Tech Stack:** PHP 8.4, Laravel 13, PHPUnit 12, SQLite in-memory for feature tests, `Mail::fake()`/`Event::fake()` (no real mail), Markdown Mailables. Mail driver stays env-configured (`log` in dev).

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** `declare(strict_types=1);` in every module file.
- **All module code under `App\Scanner\Reporting\`.** Reuse existing `App\Models\{Scan,Finding,Store,StoreScanSetting,Advisory}`, `App\Scanner\Severity`, `App\Scanner\ScanRunner`, `App\Scanner\Scheduling\ScanStoreJob` — do NOT duplicate them.
- **Always-send, one path.** The event fires from `ScanRunner::run()` (completed / completed_with_errors) AND `ScanStoreJob::failed()` (failed). Clean, findings, and failed scans all notify.
- **Idempotent.** `SendScanReport` stamps `scans.reported_at` only AFTER a successful send (or a no-recipients skip). If send throws, `reported_at` stays null so a bounded retry can deliver; once stamped, retries/duplicates are no-ops.
- **Never crash the scan.** Reporting runs in a downstream queued listener; a report failure is logged and retried, never touching the scan record or other stores. Empty recipients are logged + stamped + skipped (never email nobody, never a mid-flow silent drop).
- **Diff is computed, not persisted.** New/still-open/resolved is built at report time; the per-scan finding-row model and `resolved_at` are unchanged (persisted timelines are a later plan).
- **Untrusted content escaped.** Finding titles/detail and store fields render through Blade escaping in the Markdown mail — never raw.
- **PSR-12 (Pint).** Before each commit run `./vendor/bin/pint app/Scanner app/Models config database resources` AND `./vendor/bin/pint tests`, then verify `./vendor/bin/pint --test`. The preset drops parens from zero-arg `new` in test code. Test helpers must not be named `run()`.

## File Structure

- `database/migrations/2026_07_13_000001_add_reported_at_to_scans.php` — `scans.reported_at` nullable timestamp.
- `app/Models/Scan.php` — MODIFY: add `reported_at` to `$fillable` + datetime cast.
- `app/Scanner/Reporting/ScanCompleted.php` — event carrying the `Scan`.
- `app/Scanner/Reporting/Remediation.php` — static `check_key → one-liner` map + fallback.
- `app/Scanner/Reporting/ReportData.php` — readonly DTO consumed by the Mailable/view.
- `app/Scanner/Reporting/ReportBuilder.php` — `build(Scan): ReportData` (diff, grouping, staleness, coverage).
- `app/Scanner/Reporting/ScanReportMail.php` — Markdown Mailable.
- `resources/views/mail/scan-report.blade.php` — Markdown mail view.
- `app/Scanner/Reporting/SendScanReport.php` — queued idempotent listener.
- `app/Scanner/ScannerServiceProvider.php` — MODIFY: `boot()` with `Event::listen(ScanCompleted, SendScanReport)`.
- `app/Scanner/ScanRunner.php` — MODIFY: dispatch `ScanCompleted` after final status update.
- `app/Scanner/Scheduling/ScanStoreJob.php` — MODIFY: dispatch `ScanCompleted` in `failed()`.
- `config/scanner.php` — MODIFY: add `advisory_staleness_days`.

---

### Task 1: `scans.reported_at` migration + Scan model + ScanCompleted event

**Files:**
- Create: `database/migrations/2026_07_13_000001_add_reported_at_to_scans.php`
- Modify: `app/Models/Scan.php`
- Create: `app/Scanner/Reporting/ScanCompleted.php`
- Test: `tests/Feature/Scanner/Reporting/ReportingFoundationTest.php`

**Interfaces:**
- Produces: a migration adding nullable `timestamp('reported_at')` to `scans`.
- Produces: `App\Models\Scan` with `reported_at` in `$fillable` and cast `'reported_at' => 'datetime'`.
- Produces: `App\Scanner\Reporting\ScanCompleted` — `use Dispatchable, SerializesModels;` `__construct(public Scan $scan)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Reporting/ReportingFoundationTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ScanCompleted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportingFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_scan_has_reported_at_datetime_cast(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed', 'reported_at' => now()]);

        $this->assertInstanceOf(Carbon::class, $scan->fresh()->reported_at);
    }

    public function test_event_carries_the_scan(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed']);

        $this->assertSame($scan->id, (new ScanCompleted($scan))->scan->id);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportingFoundationTest.php`
Expected: FAIL — `reported_at` column missing / `ScanCompleted` class not found.

- [ ] **Step 3: Create the migration, update the model, create the event**

Create `database/migrations/2026_07_13_000001_add_reported_at_to_scans.php`:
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
        Schema::table('scans', function (Blueprint $table) {
            $table->timestamp('reported_at')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $table) {
            $table->dropColumn('reported_at');
        });
    }
};
```

Edit `app/Models/Scan.php` — add `reported_at` to `$fillable` and the cast. Final file:
```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scan extends Model
{
    protected $fillable = ['store_id', 'trigger', 'status', 'started_at', 'finished_at', 'summary_counts', 'error', 'reported_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'reported_at' => 'datetime',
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

Create `app/Scanner/Reporting/ScanCompleted.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Scan;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ScanCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public Scan $scan) {}
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportingFoundationTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner app/Models database tests
git add -A
git commit -m "feat: add scans.reported_at + ScanCompleted event (reporting foundation)"
```

---

### Task 2: Remediation map

**Files:**
- Create: `app/Scanner/Reporting/Remediation.php`
- Test: `tests/Unit/Scanner/Reporting/RemediationTest.php`

**Interfaces:**
- Produces: `App\Scanner\Reporting\Remediation` — `static for(string $checkKey): string`; returns a one-line remediation for each known check key (`security_headers`, `cookie_flags`, `exposed_paths`, `tls_config`, `composer_audit`, `npm_audit`, `scan`) and a generic fallback for any other key.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Reporting/RemediationTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Reporting;

use App\Scanner\Reporting\Remediation;
use PHPUnit\Framework\TestCase;

class RemediationTest extends TestCase
{
    public function test_maps_known_check_keys(): void
    {
        $this->assertStringContainsStringIgnoringCase('header', Remediation::for('security_headers'));
        $this->assertStringContainsStringIgnoringCase('cookie', Remediation::for('cookie_flags'));
        $this->assertStringContainsStringIgnoringCase('upgrade', Remediation::for('composer_audit'));
        $this->assertStringContainsStringIgnoringCase('upgrade', Remediation::for('npm_audit'));
    }

    public function test_unknown_key_gets_generic_fallback(): void
    {
        $generic = Remediation::for('something_new');
        $this->assertNotSame('', $generic);
        $this->assertStringContainsStringIgnoringCase('review', $generic);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Reporting/RemediationTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write Remediation**

Create `app/Scanner/Reporting/Remediation.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

class Remediation
{
    /** @var array<string,string> */
    private const MAP = [
        'security_headers' => 'Add the missing security response headers (e.g. Content-Security-Policy, X-Content-Type-Options, X-Frame-Options).',
        'cookie_flags' => 'Set the Secure, HttpOnly, and SameSite attributes on session cookies.',
        'exposed_paths' => 'Block public access to the exposed path and remove sensitive files from the web root.',
        'tls_config' => 'Renew or repair the TLS certificate and disable weak protocols and ciphers.',
        'composer_audit' => 'Upgrade the affected PHP (Composer) package to a fixed version.',
        'npm_audit' => 'Upgrade the affected JavaScript (npm) package to a fixed version.',
        'scan' => 'The scan could not complete; verify the store is reachable and re-run it.',
    ];

    public static function for(string $checkKey): string
    {
        return self::MAP[$checkKey] ?? "Review this finding's evidence and apply the recommended fix.";
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Reporting/RemediationTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add per-check Remediation one-liner map"
```

---

### Task 3: ReportData DTO + ReportBuilder (diff / grouping / staleness / coverage)

**Files:**
- Create: `app/Scanner/Reporting/ReportData.php`, `app/Scanner/Reporting/ReportBuilder.php`
- Modify: `config/scanner.php` (add `advisory_staleness_days`)
- Test: `tests/Feature/Scanner/Reporting/ReportBuilderTest.php`

**Interfaces:**
- Consumes: `App\Models\{Scan,Finding,Store,Advisory}`, `App\Scanner\Severity`, `config('scanner.advisory_staleness_days')`.
- Produces: `App\Scanner\Reporting\ReportData` readonly — `{ Store $store, Scan $scan, string $status, array $summaryCounts, array $groupedFindings (severityValue => Finding[]), array $newFindings ([{title,severity}]), array $resolvedFindings ([{title,severity}]), bool $advisoryStale, array $coverageGaps (string[]), bool $isClean, ?string $worstSeverity (label or null) }`.
- Produces: `App\Scanner\Reporting\ReportBuilder::build(Scan $scan): ReportData`. Diff = this scan's finding fingerprints vs the store's previous completed scan (`status IN [completed, completed_with_errors]`, `id < scan.id`, latest). `isClean` = status != failed AND no findings. `worstSeverity` = label of the highest-rank non-error finding, or null. Grouping is in `Severity::cases()` declaration order (Critical→High→Medium→Low→Info→Error last), empty groups omitted. `advisoryStale` = `max(advisory_cache.synced_at)` is null or older than the configured days.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Reporting/ReportBuilderTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
    }

    private function completedScan(Store $store): Scan
    {
        return $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()]);
    }

    private function finding(Scan $scan, Store $store, string $fingerprint, string $severity = 'high', string $title = 'Issue', string $checkKey = 'security_headers'): void
    {
        $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => $checkKey,
            'severity' => $severity,
            'title' => $title,
            'detail' => [],
            'fingerprint' => $fingerprint,
            'first_seen_at' => now(),
        ]);
    }

    public function test_diff_marks_new_still_open_and_resolved(): void
    {
        $store = $this->store();

        $prev = $this->completedScan($store);
        $this->finding($prev, $store, 'fp-shared', title: 'Shared');
        $this->finding($prev, $store, 'fp-gone', title: 'Gone');

        $current = $this->completedScan($store);
        $this->finding($current, $store, 'fp-shared', title: 'Shared');
        $this->finding($current, $store, 'fp-new', title: 'Brand New');

        $data = (new ReportBuilder)->build($current);

        $newTitles = array_column($data->newFindings, 'title');
        $resolvedTitles = array_column($data->resolvedFindings, 'title');

        $this->assertSame(['Brand New'], $newTitles);       // fp-new absent from prev
        $this->assertSame(['Gone'], $resolvedTitles);       // fp-gone absent from current
        $this->assertFalse($data->isClean);
        $this->assertSame('High', $data->worstSeverity);
    }

    public function test_groups_by_severity_in_rank_order_and_omits_empty(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);
        $this->finding($scan, $store, 'a', severity: 'low', title: 'Low one');
        $this->finding($scan, $store, 'b', severity: 'critical', title: 'Crit one');

        $data = (new ReportBuilder)->build($scan);

        $this->assertSame(['critical', 'low'], array_keys($data->groupedFindings)); // rank order, medium/high omitted
        $this->assertSame('Critical', $data->worstSeverity);
    }

    public function test_clean_scan_has_no_findings_and_is_clean(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);

        $data = (new ReportBuilder)->build($scan);

        $this->assertTrue($data->isClean);
        $this->assertNull($data->worstSeverity);
        $this->assertSame([], $data->newFindings);
    }

    public function test_advisory_staleness_flag(): void
    {
        $store = $this->store();
        $scan = $this->completedScan($store);

        // No advisories at all → stale.
        $this->assertTrue((new ReportBuilder)->build($scan)->advisoryStale);

        Advisory::create([
            'source' => 'osv', 'external_id' => 'X', 'ecosystem' => 'composer', 'package' => 'a/b',
            'affected_ranges' => [], 'fixed_versions' => [], 'severity' => 'high', 'cvss' => null,
            'summary' => 's', 'references' => [], 'synced_at' => now(),
        ]);
        $this->assertFalse((new ReportBuilder)->build($scan)->advisoryStale);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportBuilderTest.php`
Expected: FAIL — classes not found.

- [ ] **Step 3: Add config, ReportData, and ReportBuilder**

Edit `config/scanner.php` — add inside the returned array (after the existing keys):
```php
    // Advisory cache is flagged "stale" in reports if the newest synced_at is older than this.
    'advisory_staleness_days' => (int) env('SCANNER_ADVISORY_STALENESS_DAYS', 3),
```

Create `app/Scanner/Reporting/ReportData.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;

final readonly class ReportData
{
    /**
     * @param  array<string,int>  $summaryCounts
     * @param  array<string, \App\Models\Finding[]>  $groupedFindings
     * @param  array<int, array{title:string,severity:string}>  $newFindings
     * @param  array<int, array{title:string,severity:string}>  $resolvedFindings
     * @param  string[]  $coverageGaps
     */
    public function __construct(
        public Store $store,
        public Scan $scan,
        public string $status,
        public array $summaryCounts,
        public array $groupedFindings,
        public array $newFindings,
        public array $resolvedFindings,
        public bool $advisoryStale,
        public array $coverageGaps,
        public bool $isClean,
        public ?string $worstSeverity,
    ) {}
}
```

Create `app/Scanner/Reporting/ReportBuilder.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Scanner\Severity;
use Illuminate\Support\Carbon;

class ReportBuilder
{
    /** @var string[] */
    private const COVERAGE_GAPS = [
        'A01 Broken Access Control — requires authenticated testing',
        'A03 Injection — requires active payload testing',
        'A04 Insecure Design & business logic — requires manual review',
        'A08/A09 Security logging & alerting — requires internal visibility',
        'A10 Server-Side Request Forgery & exceptional conditions — requires active testing',
    ];

    public function build(Scan $scan): ReportData
    {
        $store = $scan->store;
        $findings = $scan->findings()->get();

        $previous = Scan::query()
            ->where('store_id', $scan->store_id)
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->where('id', '<', $scan->id)
            ->orderByDesc('id')
            ->first();

        $currentFingerprints = array_flip($findings->pluck('fingerprint')->all());
        $previousFindings = $previous ? $previous->findings()->get() : collect();
        $previousFingerprints = array_flip($previousFindings->pluck('fingerprint')->all());

        $newFindings = $findings
            ->filter(fn (Finding $f) => ! isset($previousFingerprints[$f->fingerprint]))
            ->map(fn (Finding $f) => ['title' => $f->title, 'severity' => $f->severity->value])
            ->values()->all();

        $resolvedFindings = $previousFindings
            ->filter(fn (Finding $f) => ! isset($currentFingerprints[$f->fingerprint]))
            ->map(fn (Finding $f) => ['title' => $f->title, 'severity' => $f->severity->value])
            ->values()->all();

        $grouped = [];
        foreach (Severity::cases() as $severity) {
            $rows = $findings->filter(fn (Finding $f) => $f->severity === $severity)->values()->all();
            if ($rows !== []) {
                $grouped[$severity->value] = $rows;
            }
        }

        $worst = $findings
            ->filter(fn (Finding $f) => $f->severity !== Severity::Error)
            ->sortByDesc(fn (Finding $f) => $f->severity->rank())
            ->first();

        $latestSync = Advisory::max('synced_at');
        $threshold = Carbon::now()->subDays((int) config('scanner.advisory_staleness_days', 3));
        $advisoryStale = $latestSync === null || Carbon::parse($latestSync)->lt($threshold);

        return new ReportData(
            store: $store,
            scan: $scan,
            status: (string) $scan->status,
            summaryCounts: (array) ($scan->summary_counts ?? []),
            groupedFindings: $grouped,
            newFindings: $newFindings,
            resolvedFindings: $resolvedFindings,
            advisoryStale: $advisoryStale,
            coverageGaps: self::COVERAGE_GAPS,
            isClean: $scan->status !== 'failed' && $findings->isEmpty(),
            worstSeverity: $worst ? ucfirst($worst->severity->value) : null,
        );
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportBuilderTest.php`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner config tests
git add -A
git commit -m "feat: add ReportBuilder + ReportData (fingerprint diff, grouping, staleness)"
```

---

### Task 4: ScanReportMail Markdown Mailable + view

**Files:**
- Create: `app/Scanner/Reporting/ScanReportMail.php`, `resources/views/mail/scan-report.blade.php`
- Test: `tests/Feature/Scanner/Reporting/ScanReportMailTest.php`

**Interfaces:**
- Consumes: `ReportData`, `Remediation`, `App\Models\Finding`.
- Produces: `App\Scanner\Reporting\ScanReportMail extends Mailable` — `__construct(public ReportData $data)`; `envelope()` subject = "All clear ✓ — {store}" (clean) / "{Worst} findings — {store}" / "Scan could not complete — {store}" (failed) / "Scan completed with errors — {store}" (only error findings); `content()` renders markdown view `mail.scan-report` with `['data' => $data]`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Reporting/ScanReportMailTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanReportMailTest extends TestCase
{
    use RefreshDatabase;

    private function scanWith(string $status, array $findings): Scan
    {
        $store = Store::create(['name' => 'Acme Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => $status, 'finished_at' => now(), 'summary_counts' => []]);
        foreach ($findings as $i => $f) {
            $scan->findings()->create([
                'store_id' => $store->id,
                'check_key' => $f['check_key'] ?? 'security_headers',
                'severity' => $f['severity'],
                'title' => $f['title'],
                'detail' => [],
                'fingerprint' => "fp-{$i}",
                'first_seen_at' => now(),
            ]);
        }

        return $scan;
    }

    public function test_findings_mail_subject_and_content(): void
    {
        $scan = $this->scanWith('completed', [
            ['severity' => 'high', 'title' => 'Missing CSP header', 'check_key' => 'security_headers'],
        ]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('High findings — Acme Shop');
        $rendered = $mail->render();
        $this->assertStringContainsString('Missing CSP header', $rendered);
        $this->assertStringContainsString('Content-Security-Policy', $rendered); // remediation line
        $this->assertStringContainsStringIgnoringCase('not assessed', $rendered); // coverage footer
    }

    public function test_clean_mail_subject(): void
    {
        $scan = $this->scanWith('completed', []);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('All clear ✓ — Acme Shop');
        $this->assertStringContainsStringIgnoringCase('all clear', $mail->render());
    }

    public function test_failed_mail_subject(): void
    {
        $scan = $this->scanWith('failed', [
            ['severity' => 'error', 'title' => 'Scan failed — target unreachable', 'check_key' => 'scan'],
        ]);
        $mail = new ScanReportMail((new ReportBuilder)->build($scan));

        $mail->assertHasSubject('Scan could not complete — Acme Shop');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ScanReportMailTest.php`
Expected: FAIL — class/view not found.

- [ ] **Step 3: Write the Mailable and the view**

Create `app/Scanner/Reporting/ScanReportMail.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ScanReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public ReportData $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.scan-report', with: ['data' => $this->data]);
    }

    private function subjectLine(): string
    {
        $store = $this->data->store->name;

        return match (true) {
            $this->data->status === 'failed' => "Scan could not complete — {$store}",
            $this->data->isClean => "All clear ✓ — {$store}",
            $this->data->worstSeverity !== null => "{$this->data->worstSeverity} findings — {$store}",
            default => "Scan completed with errors — {$store}",
        };
    }
}
```

Create `resources/views/mail/scan-report.blade.php`:
```blade
@php use App\Scanner\Reporting\Remediation; @endphp
<x-mail::message>
# Security scan report — {{ $data->store->name }}

Scanned **{{ $data->store->primary_url }}** on {{ optional($data->scan->finished_at)->toDayDateTimeString() ?? 'today' }}.

@if ($data->status === 'failed')
The scan could not complete. Please verify the store is reachable; we'll try again on the next cycle.
@elseif ($data->isClean)
## All clear ✓

No issues were detected by the passive checks in this scan.
@else
@php
    $counts = collect($data->summaryCounts)->filter(fn ($n, $sev) => $sev !== 'error');
@endphp
@if ($counts->isNotEmpty())
**Summary:** {{ $counts->map(fn ($n, $sev) => "{$n} ".ucfirst($sev))->implode(' · ') }}
@endif

@if ($data->newFindings !== [])
**New since last scan:** {{ collect($data->newFindings)->pluck('title')->implode(', ') }}
@endif
@if ($data->resolvedFindings !== [])
**Resolved since last scan:** {{ collect($data->resolvedFindings)->pluck('title')->implode(', ') }}
@endif

@foreach ($data->groupedFindings as $severity => $findings)
## {{ ucfirst($severity) }}
@foreach ($findings as $finding)
- **{{ $finding->title }}** — {{ Remediation::for($finding->check_key) }}
@endforeach
@endforeach
@endif

@if ($data->advisoryStale)
> ⚠️ The vulnerability advisory data used for dependency checks is more than a few days old; results may not reflect the very latest advisories.
@endif

---

**Not assessed by this passive scan** (require authenticated or active testing):
@foreach ($data->coverageGaps as $gap)
- {{ $gap }}
@endforeach

<x-mail::subcopy>
You are receiving this because you are listed as a recipient for security scans of {{ $data->store->name }}.
</x-mail::subcopy>
</x-mail::message>
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ScanReportMailTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add ScanReportMail Markdown mailable + view (clean/findings/failed)"
```

---

### Task 5: SendScanReport listener + event wiring

**Files:**
- Create: `app/Scanner/Reporting/SendScanReport.php`
- Modify: `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Reporting/SendScanReportTest.php`

**Interfaces:**
- Consumes: `ScanCompleted`, `ReportBuilder`, `ScanReportMail`, `App\Models\{Scan,Store,StoreScanSetting}`.
- Produces: `App\Scanner\Reporting\SendScanReport implements ShouldQueue` — `public string $queue = 'mail';` `public int $tries = 3;` `__construct(private ReportBuilder $builder)`; `handle(ScanCompleted $event): void`. If `scan.reported_at` is set → return. Recipients = `store.owner_email` (if non-empty string) + `store.settings->recipients` (array), de-duplicated. If none → `Log::warning`, stamp `reported_at`, return. Else build `ReportData`, `Mail::to($recipients)->send(new ScanReportMail($data))`, then stamp `reported_at = now()`.
- Produces: `ScannerServiceProvider::boot()` registering `Event::listen(ScanCompleted::class, SendScanReport::class)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Reporting/SendScanReportTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Reporting\ScanReportMail;
use App\Scanner\Reporting\SendScanReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendScanReportTest extends TestCase
{
    use RefreshDatabase;

    private function scan(Store $store, string $status = 'completed'): Scan
    {
        return $store->scans()->create(['trigger' => 'scheduled', 'status' => $status, 'finished_at' => now(), 'summary_counts' => []]);
    }

    private function listener(): SendScanReport
    {
        return new SendScanReport(new ReportBuilder);
    }

    public function test_sends_to_owner_and_recipients_deduped_and_stamps_reported_at(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'recipients' => ['o@shop.test', 'ops@shop.test']]);
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));

        Mail::assertSent(ScanReportMail::class, function (ScanReportMail $mail) {
            return $mail->hasTo('o@shop.test') && $mail->hasTo('ops@shop.test');
        });
        Mail::assertSent(ScanReportMail::class, 1); // owner+recipient deduped to one send
        $this->assertNotNull($scan->fresh()->reported_at);
    }

    public function test_is_idempotent_does_not_resend(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));
        $this->listener()->handle(new ScanCompleted($scan->fresh()));

        Mail::assertSent(ScanReportMail::class, 1);
    }

    public function test_no_recipients_skips_send_but_stamps_and_logs(): void
    {
        Mail::fake();
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']); // no owner_email, no settings
        $scan = $this->scan($store);

        $this->listener()->handle(new ScanCompleted($scan));

        Mail::assertNothingSent();
        $this->assertNotNull($scan->fresh()->reported_at);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/SendScanReportTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write the listener and wire the event**

Create `app/Scanner/Reporting/SendScanReport.php`:
```php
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
```

Edit `app/Scanner/ScannerServiceProvider.php` — add imports and a `boot()` method registering the listener (keep `register()` unchanged). Add to imports:
```php
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Reporting\SendScanReport;
use Illuminate\Support\Facades\Event;
```
Add this method to the class (alongside `register()`):
```php
    public function boot(): void
    {
        Event::listen(ScanCompleted::class, SendScanReport::class);
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/SendScanReportTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add SendScanReport queued idempotent listener + event wiring"
```

---

### Task 6: Fire ScanCompleted from ScanRunner + ScanStoreJob::failed + end-to-end

**Files:**
- Modify: `app/Scanner/ScanRunner.php`, `app/Scanner/Scheduling/ScanStoreJob.php`
- Test: `tests/Feature/Scanner/Reporting/ReportingEndToEndTest.php`

**Interfaces:**
- Produces: `ScanRunner::run()` dispatches `event(new ScanCompleted($scan))` immediately after the final `$scan->update([...])` (both completed and completed_with_errors paths), before `return $scan;`.
- Produces: `ScanStoreJob::failed()` dispatches `event(new ScanCompleted($scan))` after writing the failed scan + error finding.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Reporting/ReportingEndToEndTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Reporting;

use App\Models\Scan;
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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportingEndToEndTest.php`
Expected: FAIL — no `ScanCompleted` dispatched / no mail sent (event not yet fired).

- [ ] **Step 3: Fire the event from ScanRunner and ScanStoreJob::failed**

Edit `app/Scanner/ScanRunner.php` — add the import `use App\Scanner\Reporting\ScanCompleted;` and dispatch the event at the end of `run()`. The updated tail of `run()`:
```php
        $scan->update([
            'status' => $hadError ? 'completed_with_errors' : 'completed',
            'finished_at' => now(),
            'summary_counts' => $counts,
        ]);

        event(new ScanCompleted($scan));

        return $scan;
```

Edit `app/Scanner/Scheduling/ScanStoreJob.php` — add the import `use App\Scanner\Reporting\ScanCompleted;` and dispatch the event at the end of `failed()`, after the error finding is created:
```php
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Reporting/ReportingEndToEndTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Run the full suite**

Run: `./vendor/bin/phpunit`
Expected: PASS — all prior tests (Plans 1–4, 89) plus every Phase 7 test. The new `ScanCompleted` firing in `ScanRunner`/`ScanStoreJob` must not break existing tests: stores without recipients skip cleanly (logged + stamped), so no unexpected mail and no crash. If an existing test now sends mail unexpectedly, that store has an `owner_email` and the mail driver is `array`/`log` in tests — assert the suite stays green; do not modify unrelated tests unless one genuinely breaks (report it if so).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: dispatch ScanCompleted from ScanRunner + ScanStoreJob::failed (always-send)"
```

---

## Self-Review

**Spec coverage (against `2026-07-13-scanner-reporting-design.md`):**
- §3.1 `ScanCompleted` event fired from `ScanRunner::run()` + `ScanStoreJob::failed()` → Tasks 1, 6. ✔
- §3.2 `SendScanReport` queued idempotent listener (recipients, no-recipients skip, `reported_at` stamp) → Task 5. ✔
- §3.3 `ReportBuilder` (fingerprint diff vs previous completed scan, severity grouping, staleness, coverage) → Task 3. ✔
- §3.4 `ReportData` DTO → Task 3. §3.5 `Remediation` map + fallback → Task 2. ✔
- §3.6 `ScanReportMail` Markdown mailable, subject per variant, always-send (clean/findings/failed) → Task 4. ✔
- §4 data model `scans.reported_at` → Task 1. ✔
- §5 error handling: stamp only on success/skip, downstream isolation, empty-recipients logged → Tasks 5, 6. ✔
- §2 decisions: fire-from-ScanRunner (Task 6), compute-only diff (Task 3, no persisted resolved_at), lean+remediation (Tasks 2, 4). ✔

**Placeholder scan:** No TBD/TODO; every code and test step is complete and runnable. ✔

**Type consistency:** `ScanCompleted(public Scan $scan)` constructed/read identically in Tasks 1, 5, 6. `ReportBuilder::build(Scan): ReportData` consumed by the Mailable (Task 4) and listener (Task 5). `ReportData` fields (`isClean`, `worstSeverity`, `groupedFindings`, `newFindings`/`resolvedFindings`, `advisoryStale`, `coverageGaps`) read by the view/mailable exactly as defined in Task 3. `Remediation::for(string): string` used in the view (Task 4). `SendScanReport` (`$queue='mail'`, `handle(ScanCompleted)`) matches the `Event::listen` wiring. ✔

**Deferred (intentional):** admin/control-plane HTML detail view; persisted issue timeline (`resolved_at` carry); transactional provider (SES/Postmark) selection; rich per-finding prose; Phase 5 (eCommerce/PCI) — last, per the user's sequencing.
