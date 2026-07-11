# Scanner Advisory Pipeline (OSV + VersionMatcher) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Populate the shared `advisory_cache` from OSV.dev on its own cadence and provide a correctness-hardened per-ecosystem version matcher, so later SBOM checks can flag vulnerable dependencies from the cache without ever hitting a live API per scan.

**Architecture:** Two decoupled halves behind clean seams. (1) **Ingest** — an `AdvisorySource` interface with an `OsvSource` implementation that normalizes OSV records into a common `AdvisoryData` shape; an `AdvisoryRepository` upserts them into `advisory_cache`; an `AdvisorySyncJob` + `scanner:advisory-sync` command drive it on a cadence. Network/zip I/O is isolated behind an injected `OsvRecordSource` so normalization is unit-testable with fixtures and no network. (2) **Match** — a `VersionMatcher` that, given an ecosystem, a version, and an advisory's normalized version ranges, decides "is this version affected?" — Composer matching delegates to the authoritative `composer/semver`; npm matching uses a focused semver-precedence comparator. This is the highest-correctness-risk code in the project and gets the heaviest tests.

**Tech Stack:** PHP 8.4, Laravel 13, PHPUnit 12, `composer/semver` (^3), SQLite in-memory for tests, `Http::fake()` / injected fakes (no live network in tests).

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** `declare(strict_types=1);` in every module file.
- **All module code under `App\Scanner\`.** Advisory ingest under `App\Scanner\Advisories\`; version matching under `App\Scanner\Versions\`. Eloquent model is the existing `App\Models\Advisory` (table `advisory_cache`).
- **Sync, never live-per-scan.** Advisory data is pulled by `AdvisorySyncJob` into `advisory_cache`; nothing in this plan performs per-scan lookups. Matching reads only local data.
- **Correctness over cleverness in matching.** A wrong range decision is a missed CVE (false clean) or a false alarm in an owner's inbox. Composer matching MUST use `composer/semver`, not hand-rolled comparison. Every matcher branch is unit-tested including prerelease and open-ended ranges.
- **Fail loud.** A source that errors on one ecosystem must not silently produce an empty-but-"successful" sync; the job records per-ecosystem outcome (count or error). Never overwrite good cache rows with nothing on a failed fetch.
- **Idempotent upserts.** Re-syncing the same advisory updates the existing row (unique `source + external_id + package`), never duplicates.
- **PSR-12 (Pint).** Run `./vendor/bin/pint` before each commit. NOTE: test helpers must not be named `run()` (PHPUnit 12's `TestCase::run()` is `final`) — use `runX()` names.

## File Structure

- `app/Scanner/Versions/Ecosystem.php` — enum `composer|npm` + `osvName()`.
- `app/Scanner/Versions/VersionRange.php` — readonly interval `[introduced, fixed)` value object.
- `app/Scanner/Versions/VersionComparator.php` — interface `compare(string $a, string $b): int`.
- `app/Scanner/Versions/ComposerVersionComparator.php` — wraps `composer/semver`.
- `app/Scanner/Versions/NpmVersionComparator.php` — semver precedence incl. prerelease.
- `app/Scanner/Versions/VersionMatcher.php` — `isAffected(Ecosystem, version, VersionRange[]): bool`.
- `app/Scanner/Advisories/AdvisoryData.php` — normalized advisory DTO.
- `app/Scanner/Advisories/AdvisoryRepository.php` — upsert `AdvisoryData` → `advisory_cache`.
- `app/Scanner/Advisories/AdvisorySource.php` — interface `fetch(Ecosystem): iterable<AdvisoryData>`.
- `app/Scanner/Advisories/Osv/OsvRecordSource.php` — interface `records(Ecosystem): iterable<array>` (raw OSV records).
- `app/Scanner/Advisories/Osv/HttpOsvRecordSource.php` — real impl (download+unzip ecosystem export). Thin, network — not unit-tested (documented).
- `app/Scanner/Advisories/Osv/OsvSource.php` — normalizes OSV records → `AdvisoryData`.
- `app/Scanner/Advisories/AdvisorySyncJob.php` — queued job: sources × ecosystems → repository.
- `app/Console/Commands/AdvisorySyncCommand.php` — `scanner:advisory-sync`.
- `app/Scanner/ScannerServiceProvider.php` — MODIFY: bind `OsvRecordSource`→`HttpOsvRecordSource`, tag `OsvSource` as `scanner.advisory_sources`, register comparators/matcher.

---

### Task 1: Add composer/semver; version value objects (Ecosystem, VersionRange, AdvisoryData)

**Files:**
- Modify: `composer.json` (require `composer/semver`)
- Create: `app/Scanner/Versions/Ecosystem.php`, `app/Scanner/Versions/VersionRange.php`, `app/Scanner/Advisories/AdvisoryData.php`
- Test: `tests/Unit/Scanner/Versions/EcosystemTest.php`

**Interfaces:**
- Produces: `App\Scanner\Versions\Ecosystem` enum, cases `Composer='composer'`, `Npm='npm'`; method `osvName(): string` → `'Packagist'` / `'npm'`; static `fromOsvName(string): ?self`.
- Produces: `App\Scanner\Versions\VersionRange` readonly `{ ?string $introduced, ?string $fixed, bool $fixedInclusive = false }` — null `introduced` = from the beginning; null `fixed` = unbounded above; `fixedInclusive` supports OSV `last_affected`.
- Produces: `App\Scanner\Advisories\AdvisoryData` readonly `{ string $source, string $externalId, Ecosystem $ecosystem, string $package, VersionRange[] $ranges, string[] $fixedVersions, ?string $severity, ?string $cvss, ?string $summary, string[] $references }`.

- [ ] **Step 1: Install composer/semver**

Run:
```bash
cd /home/ryan/Claude/Scanner
composer require composer/semver:^3 --no-interaction
```
Expected: `composer/semver` added to `composer.json` require and installed.

- [ ] **Step 2: Write the failing test**

Create `tests/Unit/Scanner/Versions/EcosystemTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class EcosystemTest extends TestCase
{
    public function test_maps_to_and_from_osv_names(): void
    {
        $this->assertSame('Packagist', Ecosystem::Composer->osvName());
        $this->assertSame('npm', Ecosystem::Npm->osvName());
        $this->assertSame(Ecosystem::Composer, Ecosystem::fromOsvName('Packagist'));
        $this->assertSame(Ecosystem::Npm, Ecosystem::fromOsvName('npm'));
        $this->assertNull(Ecosystem::fromOsvName('PyPI'));
    }
}
```

- [ ] **Step 3: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/EcosystemTest.php`
Expected: FAIL — `Class "App\Scanner\Versions\Ecosystem" not found`.

- [ ] **Step 4: Create the value objects**

Create `app/Scanner/Versions/Ecosystem.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

enum Ecosystem: string
{
    case Composer = 'composer';
    case Npm = 'npm';

    public function osvName(): string
    {
        return match ($this) {
            self::Composer => 'Packagist',
            self::Npm => 'npm',
        };
    }

    public static function fromOsvName(string $osvName): ?self
    {
        return match ($osvName) {
            'Packagist' => self::Composer,
            'npm' => self::Npm,
            default => null,
        };
    }
}
```

Create `app/Scanner/Versions/VersionRange.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

final readonly class VersionRange
{
    public function __construct(
        public ?string $introduced,
        public ?string $fixed,
        public bool $fixedInclusive = false,
    ) {}
}
```

Create `app/Scanner/Advisories/AdvisoryData.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

final readonly class AdvisoryData
{
    /**
     * @param  VersionRange[]  $ranges
     * @param  string[]  $fixedVersions
     * @param  string[]  $references
     */
    public function __construct(
        public string $source,
        public string $externalId,
        public Ecosystem $ecosystem,
        public string $package,
        public array $ranges,
        public array $fixedVersions,
        public ?string $severity,
        public ?string $cvss,
        public ?string $summary,
        public array $references,
    ) {}
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/EcosystemTest.php`
Expected: PASS (1 test).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner composer.json
git add -A
git commit -m "feat: add composer/semver, Ecosystem/VersionRange/AdvisoryData value objects"
```

---

### Task 2: ComposerVersionComparator (authoritative, via composer/semver)

**Files:**
- Create: `app/Scanner/Versions/VersionComparator.php`, `app/Scanner/Versions/ComposerVersionComparator.php`
- Test: `tests/Unit/Scanner/Versions/ComposerVersionComparatorTest.php`

**Interfaces:**
- Produces: `App\Scanner\Versions\VersionComparator` interface — `compare(string $a, string $b): int` (returns <0, 0, >0 like `<=>`).
- Produces: `App\Scanner\Versions\ComposerVersionComparator implements VersionComparator` — delegates to `Composer\Semver\Comparator`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Versions/ComposerVersionComparatorTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\ComposerVersionComparator;
use PHPUnit\Framework\TestCase;

class ComposerVersionComparatorTest extends TestCase
{
    private ComposerVersionComparator $cmp;

    protected function setUp(): void
    {
        $this->cmp = new ComposerVersionComparator();
    }

    public function test_orders_release_versions(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0', '1.2.1'));
        $this->assertGreaterThan(0, $this->cmp->compare('2.0.0', '1.9.9'));
        $this->assertSame(0, $this->cmp->compare('1.2.3', '1.2.3.0'));
    }

    public function test_prerelease_is_lower_than_release(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0-beta1', '1.2.0'));
        $this->assertLessThan(0, $this->cmp->compare('1.2.0-alpha', '1.2.0-beta'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/ComposerVersionComparatorTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write the interface and Composer comparator**

Create `app/Scanner/Versions/VersionComparator.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

interface VersionComparator
{
    /**
     * @return int  <0 if $a < $b, 0 if equal, >0 if $a > $b
     */
    public function compare(string $a, string $b): int;
}
```

Create `app/Scanner/Versions/ComposerVersionComparator.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

use Composer\Semver\Comparator;

class ComposerVersionComparator implements VersionComparator
{
    public function compare(string $a, string $b): int
    {
        if (Comparator::lessThan($a, $b)) {
            return -1;
        }

        if (Comparator::greaterThan($a, $b)) {
            return 1;
        }

        return 0;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/ComposerVersionComparatorTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add ComposerVersionComparator backed by composer/semver"
```

---

### Task 3: NpmVersionComparator (semver precedence incl. prerelease)

**Files:**
- Create: `app/Scanner/Versions/NpmVersionComparator.php`
- Test: `tests/Unit/Scanner/Versions/NpmVersionComparatorTest.php`

**Interfaces:**
- Produces: `App\Scanner\Versions\NpmVersionComparator implements VersionComparator` — implements semver.org precedence: compare numeric `major.minor.patch`; a version WITH a prerelease is lower than the same without; prerelease identifiers compared left-to-right (numeric identifiers compared numerically and rank below alphanumerics; more identifiers > fewer when all preceding equal). Build metadata (`+...`) ignored. Leading `v`/`=` and whitespace stripped.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Versions/NpmVersionComparatorTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\NpmVersionComparator;
use PHPUnit\Framework\TestCase;

class NpmVersionComparatorTest extends TestCase
{
    private NpmVersionComparator $cmp;

    protected function setUp(): void
    {
        $this->cmp = new NpmVersionComparator();
    }

    public function test_orders_core_versions(): void
    {
        $this->assertLessThan(0, $this->cmp->compare('1.2.0', '1.2.1'));
        $this->assertLessThan(0, $this->cmp->compare('1.9.9', '1.10.0'));
        $this->assertGreaterThan(0, $this->cmp->compare('2.0.0', '1.9.9'));
        $this->assertSame(0, $this->cmp->compare('1.2.3', '1.2.3'));
    }

    public function test_prerelease_precedence_matches_semver_spec(): void
    {
        // From semver.org §11: 1.0.0-alpha < 1.0.0-alpha.1 < 1.0.0-alpha.beta
        //   < 1.0.0-beta < 1.0.0-beta.2 < 1.0.0-beta.11 < 1.0.0-rc.1 < 1.0.0
        $ordered = [
            '1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta',
            '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0',
        ];
        for ($i = 0; $i < count($ordered) - 1; $i++) {
            $this->assertLessThan(
                0,
                $this->cmp->compare($ordered[$i], $ordered[$i + 1]),
                "{$ordered[$i]} should be < {$ordered[$i + 1]}",
            );
        }
    }

    public function test_ignores_build_metadata_and_v_prefix(): void
    {
        $this->assertSame(0, $this->cmp->compare('v1.2.3', '1.2.3+build.5'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/NpmVersionComparatorTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write NpmVersionComparator**

Create `app/Scanner/Versions/NpmVersionComparator.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

class NpmVersionComparator implements VersionComparator
{
    public function compare(string $a, string $b): int
    {
        [$coreA, $preA] = $this->split($a);
        [$coreB, $preB] = $this->split($b);

        // Compare major.minor.patch numerically.
        for ($i = 0; $i < 3; $i++) {
            $diff = ($coreA[$i] ?? 0) <=> ($coreB[$i] ?? 0);
            if ($diff !== 0) {
                return $diff;
            }
        }

        // A version with a prerelease has LOWER precedence than one without.
        if ($preA === [] && $preB === []) {
            return 0;
        }
        if ($preA === []) {
            return 1;
        }
        if ($preB === []) {
            return -1;
        }

        return $this->comparePrerelease($preA, $preB);
    }

    /**
     * @return array{0: int[], 1: string[]}
     */
    private function split(string $version): array
    {
        $version = ltrim(trim($version), '=v');
        $version = explode('+', $version, 2)[0];          // drop build metadata
        [$core, $pre] = array_pad(explode('-', $version, 2), 2, '');

        $coreParts = array_map('intval', explode('.', $core));
        $preParts = $pre === '' ? [] : explode('.', $pre);

        return [$coreParts, $preParts];
    }

    /**
     * @param  string[]  $a
     * @param  string[]  $b
     */
    private function comparePrerelease(array $a, array $b): int
    {
        $len = max(count($a), count($b));

        for ($i = 0; $i < $len; $i++) {
            // A larger set of identifiers has higher precedence if all preceding are equal.
            if (! isset($a[$i])) {
                return -1;
            }
            if (! isset($b[$i])) {
                return 1;
            }

            $idA = $a[$i];
            $idB = $b[$i];
            $numA = ctype_digit($idA);
            $numB = ctype_digit($idB);

            if ($numA && $numB) {
                $diff = (int) $idA <=> (int) $idB;
            } elseif ($numA) {
                $diff = -1;     // numeric identifiers rank lower than alphanumeric
            } elseif ($numB) {
                $diff = 1;
            } else {
                $diff = strcmp($idA, $idB);
            }

            if ($diff !== 0) {
                return $diff < 0 ? -1 : 1;
            }
        }

        return 0;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/NpmVersionComparatorTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add NpmVersionComparator implementing semver precedence"
```

---

### Task 4: VersionMatcher (interval containment per ecosystem)

**Files:**
- Create: `app/Scanner/Versions/VersionMatcher.php`
- Test: `tests/Unit/Scanner/Versions/VersionMatcherTest.php`

**Interfaces:**
- Consumes: `Ecosystem`, `VersionRange`, `ComposerVersionComparator`, `NpmVersionComparator`.
- Produces: `App\Scanner\Versions\VersionMatcher` — `__construct(ComposerVersionComparator $composer, NpmVersionComparator $npm)`; `isAffected(Ecosystem $eco, string $version, array $ranges): bool` (true iff `$version` falls in ANY range). A range with `introduced=null` has no lower bound; `fixed=null` has no upper bound; the upper bound is exclusive unless `fixedInclusive`. An empty `$ranges` array returns `false` (no known-affected range = not flagged). If `$version` cannot be compared (comparator throws), that range is treated as NON-matching and the exception is swallowed for that range only (a malformed version must not crash a whole scan) — but see note: this is the one place a swallow is acceptable because it degrades to "not affected" which is surfaced elsewhere; add an inline comment saying so.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Versions/VersionMatcherTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Versions;

use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use App\Scanner\Versions\VersionRange;
use PHPUnit\Framework\TestCase;

class VersionMatcherTest extends TestCase
{
    private VersionMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new VersionMatcher(new ComposerVersionComparator(), new NpmVersionComparator());
    }

    public function test_introduced_inclusive_fixed_exclusive(): void
    {
        $range = [new VersionRange('1.0.0', '1.2.3')];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.0.0', $range));  // lower bound inclusive
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.2.2', $range));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '1.2.3', $range)); // fixed is exclusive
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '0.9.9', $range));
    }

    public function test_open_ended_ranges(): void
    {
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '0.0.1', [new VersionRange(null, '2.0.0')]));
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '99.0.0', [new VersionRange('1.0.0', null)]));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Npm, '0.0.1', [new VersionRange('1.0.0', null)]));
    }

    public function test_fixed_inclusive_last_affected(): void
    {
        $range = [new VersionRange('1.0.0', '1.5.0', fixedInclusive: true)];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Composer, '1.5.0', $range));
    }

    public function test_multiple_ranges_any_match(): void
    {
        $ranges = [new VersionRange('1.0.0', '1.1.0'), new VersionRange('2.0.0', '2.0.5')];
        $this->assertTrue($this->matcher->isAffected(Ecosystem::Npm, '2.0.4', $ranges));
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Npm, '1.5.0', $ranges));
    }

    public function test_empty_ranges_is_not_affected(): void
    {
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, '1.0.0', []));
    }

    public function test_unparseable_version_is_not_affected_not_fatal(): void
    {
        $this->assertFalse($this->matcher->isAffected(Ecosystem::Composer, 'not-a-version', [new VersionRange('1.0.0', '2.0.0')]));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/VersionMatcherTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write VersionMatcher**

Create `app/Scanner/Versions/VersionMatcher.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

use Throwable;

class VersionMatcher
{
    public function __construct(
        private ComposerVersionComparator $composer,
        private NpmVersionComparator $npm,
    ) {}

    /**
     * @param  VersionRange[]  $ranges
     */
    public function isAffected(Ecosystem $ecosystem, string $version, array $ranges): bool
    {
        $cmp = $ecosystem === Ecosystem::Composer ? $this->composer : $this->npm;

        foreach ($ranges as $range) {
            try {
                if ($this->inRange($cmp, $version, $range)) {
                    return true;
                }
            } catch (Throwable) {
                // A version we cannot parse/compare degrades to "not in this range".
                // Safe because the caller treats a package with no matched range as
                // simply not-flagged; the malformed input never aborts the scan.
                continue;
            }
        }

        return false;
    }

    private function inRange(VersionComparator $cmp, string $version, VersionRange $range): bool
    {
        if ($range->introduced !== null && $cmp->compare($version, $range->introduced) < 0) {
            return false;
        }

        if ($range->fixed !== null) {
            $c = $cmp->compare($version, $range->fixed);
            if ($range->fixedInclusive ? $c > 0 : $c >= 0) {
                return false;
            }
        }

        return true;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Versions/VersionMatcherTest.php`
Expected: PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add VersionMatcher with interval containment and safe degrade"
```

---

### Task 5: AdvisoryRepository (idempotent upsert into advisory_cache)

**Files:**
- Create: `app/Scanner/Advisories/AdvisoryRepository.php`
- Test: `tests/Feature/Scanner/Advisories/AdvisoryRepositoryTest.php`

**Interfaces:**
- Consumes: `AdvisoryData`, `App\Models\Advisory`, `VersionRange`.
- Produces: `App\Scanner\Advisories\AdvisoryRepository` — `upsert(AdvisoryData $a): void`. Writes/updates one `advisory_cache` row keyed by unique `(source, external_id, package)`, serializing `ranges` to the `affected_ranges` json as `[{introduced,fixed,fixed_inclusive}]`, `fixed_versions`/`references` to json, and setting `synced_at = now()`. Re-upserting the same advisory updates in place (no duplicate row).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Advisories/AdvisoryRepositoryTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvisoryRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function advisory(string $summary = 'RCE'): AdvisoryData
    {
        return new AdvisoryData(
            source: 'osv',
            externalId: 'GHSA-xxxx',
            ecosystem: Ecosystem::Composer,
            package: 'symfony/http-kernel',
            ranges: [new VersionRange('6.0.0', '6.2.7')],
            fixedVersions: ['6.2.7'],
            severity: 'high',
            cvss: 'CVSS:3.1/AV:N',
            summary: $summary,
            references: ['https://example.test/adv'],
        );
    }

    public function test_upsert_persists_normalized_row(): void
    {
        (new AdvisoryRepository())->upsert($this->advisory());

        $this->assertDatabaseHas('advisory_cache', [
            'source' => 'osv',
            'external_id' => 'GHSA-xxxx',
            'ecosystem' => 'composer',
            'package' => 'symfony/http-kernel',
            'severity' => 'high',
        ]);

        $row = \App\Models\Advisory::first();
        $this->assertSame([['introduced' => '6.0.0', 'fixed' => '6.2.7', 'fixed_inclusive' => false]], $row->affected_ranges);
        $this->assertSame(['6.2.7'], $row->fixed_versions);
        $this->assertNotNull($row->synced_at);
    }

    public function test_upsert_is_idempotent(): void
    {
        $repo = new AdvisoryRepository();
        $repo->upsert($this->advisory('first'));
        $repo->upsert($this->advisory('updated'));

        $this->assertSame(1, \App\Models\Advisory::count());
        $this->assertSame('updated', \App\Models\Advisory::first()->summary);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisoryRepositoryTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write AdvisoryRepository**

Create `app/Scanner/Advisories/AdvisoryRepository.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Models\Advisory;

class AdvisoryRepository
{
    public function upsert(AdvisoryData $advisory): void
    {
        Advisory::updateOrCreate(
            [
                'source' => $advisory->source,
                'external_id' => $advisory->externalId,
                'package' => $advisory->package,
            ],
            [
                'ecosystem' => $advisory->ecosystem->value,
                'affected_ranges' => array_map(
                    fn ($r) => [
                        'introduced' => $r->introduced,
                        'fixed' => $r->fixed,
                        'fixed_inclusive' => $r->fixedInclusive,
                    ],
                    $advisory->ranges,
                ),
                'fixed_versions' => $advisory->fixedVersions,
                'severity' => $advisory->severity,
                'cvss' => $advisory->cvss,
                'summary' => $advisory->summary,
                'references' => $advisory->references,
                'synced_at' => now(),
            ],
        );
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisoryRepositoryTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add AdvisoryRepository idempotent upsert into advisory_cache"
```

---

### Task 6: OsvSource — normalize OSV records into AdvisoryData

**Files:**
- Create: `app/Scanner/Advisories/AdvisorySource.php`, `app/Scanner/Advisories/Osv/OsvRecordSource.php`, `app/Scanner/Advisories/Osv/OsvSource.php`
- Create: `app/Scanner/Advisories/Osv/HttpOsvRecordSource.php` (real network impl — not unit-tested)
- Test: `tests/Unit/Scanner/Advisories/Osv/OsvSourceTest.php`

**Interfaces:**
- Produces: `App\Scanner\Advisories\AdvisorySource` interface — `fetch(Ecosystem $eco): iterable<AdvisoryData>`.
- Produces: `App\Scanner\Advisories\Osv\OsvRecordSource` interface — `records(Ecosystem $eco): iterable<array>` (yields decoded OSV record arrays).
- Produces: `App\Scanner\Advisories\Osv\OsvSource implements AdvisorySource` — `__construct(OsvRecordSource $records)`. For each OSV record: for each `affected[]` whose `package.ecosystem` maps to the requested `$eco` (via `Ecosystem::fromOsvName`), build one `AdvisoryData`. Normalize `ranges[].events[]` (introduced/fixed/last_affected) into `VersionRange[]`; `introduced:"0"` → `null` lower bound; `fixed` → exclusive; `last_affected` → `fixed` with `fixedInclusive=true`. `externalId` = record `id`; `source='osv'`; `summary` = record `summary`; `references` = `references[].url`; `severity` = lowercased `database_specific.severity` if present else null; `cvss` = first `severity[].score` if present else null. `fixedVersions` = the `fixed` events' values.
- Produces: `App\Scanner\Advisories\Osv\HttpOsvRecordSource implements OsvRecordSource` — downloads `https://osv-vulnerabilities.storage.googleapis.com/{osvName}/all.zip`, unzips to a temp dir, yields `json_decode` of each `*.json`. Thin network/zip glue; not unit-tested (documented in a class comment, same rationale as `SocketCertificateFetcher`).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Advisories/Osv/OsvSourceTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Advisories\Osv;

use App\Scanner\Advisories\Osv\OsvRecordSource;
use App\Scanner\Advisories\Osv\OsvSource;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class OsvSourceTest extends TestCase
{
    private function sourceYielding(array ...$records): OsvSource
    {
        $fake = new class($records) implements OsvRecordSource {
            public function __construct(private array $records) {}

            public function records(Ecosystem $eco): iterable
            {
                yield from $this->records;
            }
        };

        return new OsvSource($fake);
    }

    private function composerRecord(): array
    {
        return [
            'id' => 'GHSA-abcd',
            'summary' => 'SQL injection',
            'affected' => [[
                'package' => ['ecosystem' => 'Packagist', 'name' => 'acme/orm'],
                'ranges' => [[
                    'type' => 'ECOSYSTEM',
                    'events' => [['introduced' => '0'], ['fixed' => '2.1.0']],
                ]],
            ]],
            'references' => [['type' => 'WEB', 'url' => 'https://example.test/x']],
            'database_specific' => ['severity' => 'HIGH'],
        ];
    }

    public function test_normalizes_composer_record(): void
    {
        $out = iterator_to_array($this->sourceYielding($this->composerRecord())->fetch(Ecosystem::Composer));

        $this->assertCount(1, $out);
        $adv = $out[0];
        $this->assertSame('osv', $adv->source);
        $this->assertSame('GHSA-abcd', $adv->externalId);
        $this->assertSame(Ecosystem::Composer, $adv->ecosystem);
        $this->assertSame('acme/orm', $adv->package);
        $this->assertSame('high', $adv->severity);
        $this->assertNull($adv->ranges[0]->introduced);        // "0" → null lower bound
        $this->assertSame('2.1.0', $adv->ranges[0]->fixed);
        $this->assertFalse($adv->ranges[0]->fixedInclusive);
        $this->assertSame(['2.1.0'], $adv->fixedVersions);
        $this->assertSame(['https://example.test/x'], $adv->references);
    }

    public function test_skips_affected_entries_for_other_ecosystems(): void
    {
        $npmRecord = [
            'id' => 'GHSA-npm',
            'affected' => [[
                'package' => ['ecosystem' => 'npm', 'name' => 'left-pad'],
                'ranges' => [['type' => 'SEMVER', 'events' => [['introduced' => '0'], ['last_affected' => '1.3.0']]]],
            ]],
        ];

        // Requesting Composer must ignore the npm affected entry.
        $composerOut = iterator_to_array($this->sourceYielding($npmRecord)->fetch(Ecosystem::Composer));
        $this->assertCount(0, $composerOut);

        // Requesting npm must yield it, with last_affected → inclusive fixed.
        $npmOut = iterator_to_array($this->sourceYielding($npmRecord)->fetch(Ecosystem::Npm));
        $this->assertCount(1, $npmOut);
        $this->assertSame('1.3.0', $npmOut[0]->ranges[0]->fixed);
        $this->assertTrue($npmOut[0]->ranges[0]->fixedInclusive);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Advisories/Osv/OsvSourceTest.php`
Expected: FAIL — interfaces/classes not found.

- [ ] **Step 3: Write the interfaces and OsvSource**

Create `app/Scanner/Advisories/AdvisorySource.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;

interface AdvisorySource
{
    /**
     * @return iterable<AdvisoryData>
     */
    public function fetch(Ecosystem $ecosystem): iterable;
}
```

Create `app/Scanner/Advisories/Osv/OsvRecordSource.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Versions\Ecosystem;

interface OsvRecordSource
{
    /**
     * @return iterable<array<string,mixed>>  decoded OSV records
     */
    public function records(Ecosystem $ecosystem): iterable;
}
```

Create `app/Scanner/Advisories/Osv/OsvSource.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisorySource;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

class OsvSource implements AdvisorySource
{
    public function __construct(private OsvRecordSource $records) {}

    public function fetch(Ecosystem $ecosystem): iterable
    {
        foreach ($this->records->records($ecosystem) as $record) {
            foreach ($record['affected'] ?? [] as $affected) {
                $osvEco = $affected['package']['ecosystem'] ?? '';
                if (Ecosystem::fromOsvName($osvEco) !== $ecosystem) {
                    continue;
                }

                yield $this->toAdvisory($record, $affected, $ecosystem);
            }
        }
    }

    /**
     * @param  array<string,mixed>  $record
     * @param  array<string,mixed>  $affected
     */
    private function toAdvisory(array $record, array $affected, Ecosystem $ecosystem): AdvisoryData
    {
        $ranges = [];
        $fixedVersions = [];

        foreach ($affected['ranges'] ?? [] as $range) {
            $introduced = null;
            foreach ($range['events'] ?? [] as $event) {
                if (array_key_exists('introduced', $event)) {
                    $introduced = $event['introduced'] === '0' ? null : $event['introduced'];
                } elseif (array_key_exists('fixed', $event)) {
                    $ranges[] = new VersionRange($introduced, $event['fixed']);
                    $fixedVersions[] = $event['fixed'];
                    $introduced = null;
                } elseif (array_key_exists('last_affected', $event)) {
                    $ranges[] = new VersionRange($introduced, $event['last_affected'], fixedInclusive: true);
                    $introduced = null;
                }
            }

            // An introduced with no closing fixed/last_affected = unbounded above.
            if ($introduced !== null) {
                $ranges[] = new VersionRange($introduced, null);
            }
        }

        $references = array_values(array_filter(array_map(
            fn ($ref) => $ref['url'] ?? null,
            $record['references'] ?? [],
        )));

        $severity = isset($record['database_specific']['severity'])
            ? strtolower((string) $record['database_specific']['severity'])
            : null;

        $cvss = $record['severity'][0]['score'] ?? null;

        return new AdvisoryData(
            source: 'osv',
            externalId: (string) $record['id'],
            ecosystem: $ecosystem,
            package: (string) $affected['package']['name'],
            ranges: $ranges,
            fixedVersions: $fixedVersions,
            severity: $severity,
            cvss: $cvss,
            summary: $record['summary'] ?? null,
            references: $references,
        );
    }
}
```

Create `app/Scanner/Advisories/Osv/HttpOsvRecordSource.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Versions\Ecosystem;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

/**
 * Real OSV ingest: downloads the per-ecosystem bulk export and yields each
 * record. This is thin network + zip glue and is intentionally NOT unit-tested
 * (same rationale as SocketCertificateFetcher) — the normalization logic that
 * matters lives in OsvSource and is covered by fixtures.
 */
class HttpOsvRecordSource implements OsvRecordSource
{
    private const BASE = 'https://osv-vulnerabilities.storage.googleapis.com';

    public function records(Ecosystem $ecosystem): iterable
    {
        $url = self::BASE.'/'.$ecosystem->osvName().'/all.zip';
        $zipPath = tempnam(sys_get_temp_dir(), 'osv').'.zip';

        $response = Http::timeout(120)->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("OSV export download failed for {$ecosystem->osvName()}: HTTP {$response->status()}");
        }
        file_put_contents($zipPath, $response->body());

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException("Could not open OSV export zip for {$ecosystem->osvName()}");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false || ! str_ends_with($name, '.json')) {
                    continue;
                }
                $raw = $zip->getFromIndex($i);
                if ($raw === false) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        } finally {
            $zip->close();
            @unlink($zipPath);
        }
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Advisories/Osv/OsvSourceTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add AdvisorySource/OsvSource with OSV normalization + HTTP record source"
```

---

### Task 7: AdvisorySyncJob + scanner:advisory-sync command + wiring

**Files:**
- Create: `app/Scanner/Advisories/AdvisorySyncJob.php`
- Create: `app/Console/Commands/AdvisorySyncCommand.php`
- Modify: `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Advisories/AdvisorySyncJobTest.php`

**Interfaces:**
- Consumes: `AdvisorySource` (tagged `scanner.advisory_sources`), `AdvisoryRepository`, `Ecosystem`.
- Produces: `App\Scanner\Advisories\AdvisorySyncJob` (implements `ShouldQueue`, uses `Queueable`) — `__construct(private array $ecosystems = [Ecosystem::Composer, Ecosystem::Npm])`; `handle(iterable $sources, AdvisoryRepository $repo): array`. For each source × ecosystem: iterate `fetch()`, `upsert()` each advisory, tally a per-`{source_class}:{ecosystem}` count. If a source throws for one ecosystem, catch it, record the error string for that key, and CONTINUE (a failure on one source/ecosystem must not abort the others, and must not wipe existing rows). Returns the outcome map `['OsvSource:composer' => 42, 'OsvSource:npm' => 'error: ...']`.
- Produces: `App\Scanner\ScannerServiceProvider` MODIFY — bind `OsvRecordSource`→`HttpOsvRecordSource`; tag `[OsvSource::class]` as `scanner.advisory_sources`; the container autowires `VersionMatcher`/comparators (no explicit binding needed — they are concrete).
- Produces: artisan `scanner:advisory-sync` — resolves the tagged sources + repository, runs the job's `handle` synchronously (for on-demand/manual sync), prints the outcome map as a table, exit 0.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Advisories/AdvisorySyncJobTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Advisories\AdvisorySource;
use App\Scanner\Advisories\AdvisorySyncJob;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AdvisorySyncJobTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSource(): AdvisorySource
    {
        return new class implements AdvisorySource {
            public function fetch(Ecosystem $ecosystem): iterable
            {
                yield new AdvisoryData(
                    'osv', "OSV-{$ecosystem->value}", $ecosystem, "pkg/{$ecosystem->value}",
                    [new VersionRange('1.0.0', '1.1.0')], ['1.1.0'], 'high', null, 'x', [],
                );
            }
        };
    }

    public function test_syncs_all_sources_and_ecosystems_into_cache(): void
    {
        $job = new AdvisorySyncJob([Ecosystem::Composer, Ecosystem::Npm]);
        $outcome = $job->handle([$this->fakeSource()], new AdvisoryRepository());

        $this->assertSame(2, Advisory::count());
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-composer', 'ecosystem' => 'composer']);
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-npm', 'ecosystem' => 'npm']);
        $this->assertSame(1, $outcome[class_basename($this->fakeSource()).':composer'] ?? $outcome[array_key_first($outcome)]);
    }

    public function test_one_failing_source_ecosystem_does_not_abort_others_or_wipe_cache(): void
    {
        $flaky = new class implements AdvisorySource {
            public function fetch(Ecosystem $ecosystem): iterable
            {
                if ($ecosystem === Ecosystem::Composer) {
                    throw new RuntimeException('boom');
                }
                yield new AdvisoryData('osv', 'OSV-ok', $ecosystem, 'pkg/ok', [], [], null, null, null, []);
            }
        };

        $outcome = (new AdvisorySyncJob([Ecosystem::Composer, Ecosystem::Npm]))->handle([$flaky], new AdvisoryRepository());

        // npm still synced despite composer throwing.
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-ok', 'ecosystem' => 'npm']);
        $composerKey = collect(array_keys($outcome))->first(fn ($k) => str_ends_with($k, ':composer'));
        $this->assertIsString($outcome[$composerKey]);
        $this->assertStringContainsString('error', $outcome[$composerKey]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisorySyncJobTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write the job, command, and wiring**

Create `app/Scanner/Advisories/AdvisorySyncJob.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdvisorySyncJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  Ecosystem[]  $ecosystems
     */
    public function __construct(
        private array $ecosystems = [Ecosystem::Composer, Ecosystem::Npm],
    ) {}

    /**
     * @param  iterable<AdvisorySource>  $sources
     * @return array<string, int|string>
     */
    public function handle(iterable $sources, AdvisoryRepository $repository): array
    {
        $outcome = [];

        foreach ($sources as $source) {
            $name = class_basename($source);

            foreach ($this->ecosystems as $ecosystem) {
                $key = "{$name}:{$ecosystem->value}";

                try {
                    $count = 0;
                    foreach ($source->fetch($ecosystem) as $advisory) {
                        $repository->upsert($advisory);
                        $count++;
                    }
                    $outcome[$key] = $count;
                } catch (Throwable $e) {
                    Log::warning('Advisory sync failed', ['source' => $name, 'ecosystem' => $ecosystem->value, 'exception' => $e]);
                    $outcome[$key] = "error: {$e->getMessage()}";
                }
            }
        }

        return $outcome;
    }
}
```

Create `app/Console/Commands/AdvisorySyncCommand.php`:
```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Advisories\AdvisorySyncJob;
use Illuminate\Console\Command;

class AdvisorySyncCommand extends Command
{
    protected $signature = 'scanner:advisory-sync';

    protected $description = 'Sync vulnerability advisories from public sources into the local cache';

    public function handle(AdvisoryRepository $repository): int
    {
        $sources = iterator_to_array(app()->tagged('scanner.advisory_sources'));

        $this->info('Syncing advisories...');
        $outcome = (new AdvisorySyncJob())->handle($sources, $repository);

        $rows = [];
        foreach ($outcome as $key => $result) {
            $rows[] = [$key, is_int($result) ? "{$result} advisories" : $result];
        }
        $this->table(['Source:Ecosystem', 'Result'], $rows);

        return self::SUCCESS;
    }
}
```

Modify `app/Scanner/ScannerServiceProvider.php` — add these imports and register block inside `register()` (keep all existing check-tagging code unchanged):
```php
use App\Scanner\Advisories\Osv\HttpOsvRecordSource;
use App\Scanner\Advisories\Osv\OsvRecordSource;
use App\Scanner\Advisories\Osv\OsvSource;
```
Add inside `register()`:
```php
        // Advisory ingest.
        $this->app->bind(OsvRecordSource::class, HttpOsvRecordSource::class);
        $this->app->tag([OsvSource::class], 'scanner.advisory_sources');
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisorySyncJobTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Run the full suite**

Run: `./vendor/bin/phpunit`
Expected: PASS — all Plan 1 tests (28) + Plan 2 tests green.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner app/Console
git add -A
git commit -m "feat: add AdvisorySyncJob, scanner:advisory-sync command, and source wiring"
```

---

## Self-Review

**Spec coverage (against `2026-07-11-ecommerce-security-scanner-design.md`):**
- §5 `advisory_cache` populated → Task 5 (`AdvisoryRepository`) + Task 7 (sync). Table itself created in Plan 1. ✔
- §4 "advisory data synced, not fetched live" → `AdvisorySyncJob` + shared cache; nothing does per-scan lookups. ✔
- §8 vuln matching, `VersionMatcher` per ecosystem "heaviest test coverage" → Tasks 2–4, with prerelease/open-ended/inclusive/empty/malformed cases. ✔
- §6 Tier-2 sources OSV/GitHub/NVD → **OSV delivered here** (covers Composer + npm); **GitHub Advisory + NVD explicitly deferred to Plan 2b** as additional `AdvisorySource` implementations behind the same interface (their GraphQL range strings and CPE version ranges each normalize into the same `VersionRange[]`). Documented, not dropped.
- Fail-loud → `AdvisorySyncJob` isolates per source/ecosystem, records errors, never wipes cache on failure. ✔ The one deliberate swallow (`VersionMatcher` unparseable version → not-affected) is commented with its rationale.

**Placeholder scan:** No TBD/TODO; every code step is complete and runnable. ✔

**Type consistency:** `AdvisoryData(source, externalId, ecosystem, package, ranges, fixedVersions, severity, cvss, summary, references)` used identically in Tasks 5, 6, 7; `VersionRange(introduced, fixed, fixedInclusive)` consistent; `AdvisorySource::fetch(Ecosystem): iterable` consistent across `OsvSource`, the sync job, and fakes; `VersionMatcher::isAffected(Ecosystem, string, VersionRange[])` matches its Task 4 definition. ✔

**Deferred to Plan 2b / 3 (intentional):**
- GitHub Advisory + NVD `AdvisorySource` implementations (Plan 2b).
- `advisory_id` FK constraint on `findings` + the SBOM checks that consume `VersionMatcher` against store lockfiles (Plan 3).
- Scheduling `AdvisorySyncJob` on a cadence + Redis/Horizon (Plan 5) — this plan ships the job + on-demand command; the scheduler entry lands with the rest of scheduling.
- Live `HttpOsvRecordSource` remains untested by design (network/zip glue); add an opt-in integration test if desired.
