# Scanner SBOM Checks (composer_audit + npm_audit) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Flag vulnerable dependencies in each store's lockfiles by reading its `composer.lock` / `package-lock.json`, looking up affected packages in the shared `advisory_cache`, and matching versions with the existing `VersionMatcher` — producing `composer_audit` / `npm_audit` findings linked to the advisory that matched.

**Architecture:** A `ManifestProvider` seam turns a `StoreTarget` into a normalized `Manifest` (a list of `Package{ecosystem,name,version}`), parsed from lockfiles by pure `ComposerLockParser` / `PackageLockParser`. The real `FilesystemManifestProvider` reads lockfiles the control-plane has staged per store; when none exist it returns `null` so the SBOM checks cleanly no-op (never a false "clean"). Two `Check` implementations — `ComposerAuditCheck` and `NpmAuditCheck` — share an abstract `SbomAuditCheck` base: for each package of their ecosystem they call a new `AdvisoryRepository::forPackage()` read path (hydrating `advisory_cache` rows into `CachedAdvisory` with `VersionRange[]`) and ask `VersionMatcher::isAffected()`; a match becomes a `FindingData` carrying the advisory's id. `FindingData` gains an optional `advisoryId`, and `ScanRunner::persist()` is extended to write `findings.advisory_id`, wiring the advisory linkage the schema already reserves.

**Tech Stack:** PHP 8.4, Laravel 13, PHPUnit 12, SQLite in-memory for feature tests, no live network (lockfiles are local files; advisories come from the cache seeded in tests). Reuses `composer/semver` (via `VersionMatcher`) from Plan 2.

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** `declare(strict_types=1);` in every module file.
- **All module code under `App\Scanner\`.** SBOM code under `App\Scanner\Sbom\`; advisory read path stays in `App\Scanner\Advisories\`. Reuse the existing `App\Scanner\Versions\Ecosystem`, `VersionRange`, `VersionMatcher` and `App\Models\Advisory` — do NOT duplicate them.
- **Read the cache, never fetch live.** SBOM checks read only `advisory_cache` (populated by Plan 2's `AdvisorySyncJob`). No check performs an outbound advisory API call.
- **Never a false "clean."** A store with no available manifest → the SBOM check returns zero findings but MUST NOT crash and MUST NOT be reported as "audited clean" (the coverage-gap footer in Plan 7 discloses SBOM was not assessed). A malformed version degrades to "not affected" inside `VersionMatcher` (already implemented), never aborting the scan.
- **Passive & read-only.** Lockfiles are read from local storage the control-plane provides; the scanner never contacts the store to obtain them.
- **Fail loud on genuine errors.** Parser given non-JSON returns `[]` (a missing/garbled lockfile is "no packages", not a fatal) — but any exception thrown inside a check still surfaces via `ScanRunner`'s per-check `try/catch` as an `error` finding; do not add broad swallow blocks inside the checks.
- **DRY.** `ComposerAuditCheck` and `NpmAuditCheck` differ only by `key()` + ecosystem; all shared logic lives in `SbomAuditCheck`.
- **PSR-12 (Pint).** Run `./vendor/bin/pint` on touched dirs before each commit. Test helper methods must not be named `run()` (PHPUnit 12's `TestCase::run()` is `final`).

## File Structure

- `app/Scanner/Sbom/Package.php` — readonly `{Ecosystem $ecosystem, string $name, string $version}`.
- `app/Scanner/Sbom/Manifest.php` — readonly `{Package[] $packages}` + `packagesFor(Ecosystem): Package[]`.
- `app/Scanner/Sbom/ComposerLockParser.php` — `parse(string $contents): Package[]` (composer.lock).
- `app/Scanner/Sbom/PackageLockParser.php` — `parse(string $contents): Package[]` (package-lock.json v1/v2/v3).
- `app/Scanner/Sbom/ManifestProvider.php` — interface `manifestFor(StoreTarget): ?Manifest`.
- `app/Scanner/Sbom/FilesystemManifestProvider.php` — real impl reading per-store lockfiles from a base path; composes both parsers.
- `app/Scanner/Advisories/CachedAdvisory.php` — readonly hydrated advisory row (id + `VersionRange[]`).
- `app/Scanner/Advisories/AdvisoryRepository.php` — MODIFY: add `forPackage(Ecosystem, string): CachedAdvisory[]`.
- `app/Scanner/FindingData.php` — MODIFY: add optional `?int $advisoryId = null`.
- `app/Scanner/ScanRunner.php` — MODIFY: persist `advisory_id` from the finding.
- `app/Scanner/Checks/SbomAuditCheck.php` — abstract base implementing `Check::run()`.
- `app/Scanner/Checks/ComposerAuditCheck.php` — `key()='composer_audit'`, Composer ecosystem.
- `app/Scanner/Checks/NpmAuditCheck.php` — `key()='npm_audit'`, Npm ecosystem.
- `config/scanner.php` — MODIFY: add `manifest_path`.
- `app/Scanner/ScannerServiceProvider.php` — MODIFY: bind `ManifestProvider`→`FilesystemManifestProvider`; register the two checks in `CHECKS`.

---

### Task 1: SBOM value objects (Package, Manifest)

**Files:**
- Create: `app/Scanner/Sbom/Package.php`, `app/Scanner/Sbom/Manifest.php`
- Test: `tests/Unit/Scanner/Sbom/ManifestTest.php`

**Interfaces:**
- Produces: `App\Scanner\Sbom\Package` readonly `{ Ecosystem $ecosystem, string $name, string $version }`.
- Produces: `App\Scanner\Sbom\Manifest` readonly `{ Package[] $packages }`; `packagesFor(Ecosystem $ecosystem): Package[]` returns only packages of that ecosystem (re-indexed).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Sbom/ManifestTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\Package;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class ManifestTest extends TestCase
{
    public function test_packages_for_filters_by_ecosystem(): void
    {
        $manifest = new Manifest([
            new Package(Ecosystem::Composer, 'acme/orm', '1.2.0'),
            new Package(Ecosystem::Npm, 'left-pad', '1.3.0'),
            new Package(Ecosystem::Composer, 'acme/http', '2.0.0'),
        ]);

        $composer = $manifest->packagesFor(Ecosystem::Composer);
        $this->assertCount(2, $composer);
        $this->assertSame('acme/orm', $composer[0]->name);
        $this->assertSame('acme/http', $composer[1]->name);

        $npm = $manifest->packagesFor(Ecosystem::Npm);
        $this->assertCount(1, $npm);
        $this->assertSame('left-pad', $npm[0]->name);
    }

    public function test_packages_for_empty_manifest_is_empty(): void
    {
        $this->assertSame([], (new Manifest([]))->packagesFor(Ecosystem::Composer));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/ManifestTest.php`
Expected: FAIL — `Class "App\Scanner\Sbom\Package" not found`.

- [ ] **Step 3: Create the value objects**

Create `app/Scanner/Sbom/Package.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

final readonly class Package
{
    public function __construct(
        public Ecosystem $ecosystem,
        public string $name,
        public string $version,
    ) {}
}
```

Create `app/Scanner/Sbom/Manifest.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

final readonly class Manifest
{
    /**
     * @param  Package[]  $packages
     */
    public function __construct(
        public array $packages,
    ) {}

    /**
     * @return Package[]
     */
    public function packagesFor(Ecosystem $ecosystem): array
    {
        return array_values(array_filter(
            $this->packages,
            fn (Package $package) => $package->ecosystem === $ecosystem,
        ));
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/ManifestTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add SBOM Package/Manifest value objects"
```

---

### Task 2: ComposerLockParser

**Files:**
- Create: `app/Scanner/Sbom/ComposerLockParser.php`
- Test: `tests/Unit/Scanner/Sbom/ComposerLockParserTest.php`

**Interfaces:**
- Produces: `App\Scanner\Sbom\ComposerLockParser` — `parse(string $contents): Package[]`. Reads the `packages` and `packages-dev` arrays of a `composer.lock`; each entry with string `name` + `version` becomes a `Package(Ecosystem::Composer, name, version)`. Non-JSON or missing sections yield `[]` (never throws).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Sbom/ComposerLockParserTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class ComposerLockParserTest extends TestCase
{
    public function test_parses_runtime_and_dev_packages(): void
    {
        $json = json_encode([
            'packages' => [
                ['name' => 'symfony/http-kernel', 'version' => '6.2.5'],
                ['name' => 'acme/orm', 'version' => 'v1.2.0'],
            ],
            'packages-dev' => [
                ['name' => 'phpunit/phpunit', 'version' => '11.0.0'],
            ],
        ]);

        $packages = (new ComposerLockParser())->parse($json);

        $this->assertCount(3, $packages);
        $this->assertSame(Ecosystem::Composer, $packages[0]->ecosystem);
        $this->assertSame('symfony/http-kernel', $packages[0]->name);
        $this->assertSame('6.2.5', $packages[0]->version);
        $this->assertSame('v1.2.0', $packages[1]->version);   // preserved verbatim; matcher normalizes
        $this->assertSame('phpunit/phpunit', $packages[2]->name);
    }

    public function test_ignores_entries_missing_name_or_version(): void
    {
        $json = json_encode([
            'packages' => [
                ['name' => 'acme/ok', 'version' => '1.0.0'],
                ['name' => 'acme/no-version'],
                ['version' => '9.9.9'],
            ],
        ]);

        $packages = (new ComposerLockParser())->parse($json);

        $this->assertCount(1, $packages);
        $this->assertSame('acme/ok', $packages[0]->name);
    }

    public function test_non_json_yields_empty(): void
    {
        $this->assertSame([], (new ComposerLockParser())->parse('not json {'));
        $this->assertSame([], (new ComposerLockParser())->parse(''));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/ComposerLockParserTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write ComposerLockParser**

Create `app/Scanner/Sbom/ComposerLockParser.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

class ComposerLockParser
{
    /**
     * @return Package[]
     */
    public function parse(string $contents): array
    {
        $data = json_decode($contents, true);
        if (! is_array($data)) {
            return [];
        }

        $packages = [];

        foreach (['packages', 'packages-dev'] as $section) {
            foreach ($data[$section] ?? [] as $entry) {
                $name = $entry['name'] ?? null;
                $version = $entry['version'] ?? null;

                if (is_string($name) && is_string($version)) {
                    $packages[] = new Package(Ecosystem::Composer, $name, $version);
                }
            }
        }

        return $packages;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/ComposerLockParserTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add ComposerLockParser (composer.lock -> Package[])"
```

---

### Task 3: PackageLockParser (npm v1/v2/v3)

**Files:**
- Create: `app/Scanner/Sbom/PackageLockParser.php`
- Test: `tests/Unit/Scanner/Sbom/PackageLockParserTest.php`

**Interfaces:**
- Produces: `App\Scanner\Sbom\PackageLockParser` — `parse(string $contents): Package[]`. Prefers lockfile v2/v3 `packages` object (keys are install paths like `node_modules/@scope/name`; the package name is the substring after the LAST `node_modules/`; the root key `""` is skipped; entries without a `version` are skipped). Falls back to v1 `dependencies` (recursing into nested `dependencies`). Non-JSON yields `[]`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Sbom/PackageLockParserTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\PackageLockParser;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class PackageLockParserTest extends TestCase
{
    public function test_parses_v3_packages_map_including_scoped_and_nested(): void
    {
        $json = json_encode([
            'lockfileVersion' => 3,
            'packages' => [
                '' => ['name' => 'root-app', 'version' => '1.0.0'],           // root, skipped
                'node_modules/lodash' => ['version' => '4.17.20'],
                'node_modules/@babel/core' => ['version' => '7.0.0'],
                'node_modules/a/node_modules/nested' => ['version' => '2.2.2'], // deep dep -> "nested"
                'node_modules/no-version' => ['resolved' => 'https://x'],        // skipped
            ],
        ]);

        $packages = (new PackageLockParser())->parse($json);

        $names = array_map(fn ($p) => $p->name, $packages);
        $this->assertContains('lodash', $names);
        $this->assertContains('@babel/core', $names);
        $this->assertContains('nested', $names);
        $this->assertNotContains('root-app', $names);
        $this->assertCount(3, $packages);
        $this->assertSame(Ecosystem::Npm, $packages[0]->ecosystem);
    }

    public function test_falls_back_to_v1_dependencies_recursively(): void
    {
        $json = json_encode([
            'lockfileVersion' => 1,
            'dependencies' => [
                'lodash' => ['version' => '4.17.20'],
                'chalk' => [
                    'version' => '2.4.2',
                    'dependencies' => [
                        'ansi-styles' => ['version' => '3.2.1'],
                    ],
                ],
            ],
        ]);

        $packages = (new PackageLockParser())->parse($json);
        $names = array_map(fn ($p) => $p->name, $packages);

        $this->assertContains('lodash', $names);
        $this->assertContains('chalk', $names);
        $this->assertContains('ansi-styles', $names);
        $this->assertCount(3, $packages);
    }

    public function test_non_json_yields_empty(): void
    {
        $this->assertSame([], (new PackageLockParser())->parse('nope'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/PackageLockParserTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Write PackageLockParser**

Create `app/Scanner/Sbom/PackageLockParser.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

class PackageLockParser
{
    private const NODE_MODULES = 'node_modules/';

    /**
     * @return Package[]
     */
    public function parse(string $contents): array
    {
        $data = json_decode($contents, true);
        if (! is_array($data)) {
            return [];
        }

        if (isset($data['packages']) && is_array($data['packages'])) {
            return $this->fromPackagesMap($data['packages']);
        }

        if (isset($data['dependencies']) && is_array($data['dependencies'])) {
            return $this->fromDependencies($data['dependencies']);
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $packages
     * @return Package[]
     */
    private function fromPackagesMap(array $packages): array
    {
        $out = [];

        foreach ($packages as $path => $meta) {
            if ($path === '' || ! is_array($meta) || ! isset($meta['version'])) {
                continue;
            }

            $pos = strrpos((string) $path, self::NODE_MODULES);
            if ($pos === false) {
                continue;
            }

            $name = substr((string) $path, $pos + strlen(self::NODE_MODULES));
            if ($name === '') {
                continue;
            }

            $out[] = new Package(Ecosystem::Npm, $name, (string) $meta['version']);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $dependencies
     * @return Package[]
     */
    private function fromDependencies(array $dependencies): array
    {
        $out = [];

        foreach ($dependencies as $name => $meta) {
            if (! is_array($meta)) {
                continue;
            }

            if (isset($meta['version'])) {
                $out[] = new Package(Ecosystem::Npm, (string) $name, (string) $meta['version']);
            }

            if (isset($meta['dependencies']) && is_array($meta['dependencies'])) {
                $out = array_merge($out, $this->fromDependencies($meta['dependencies']));
            }
        }

        return $out;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/PackageLockParserTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add PackageLockParser (npm lockfile v1/v2/v3 -> Package[])"
```

---

### Task 4: ManifestProvider seam + FilesystemManifestProvider

**Files:**
- Modify: `config/scanner.php` (add `manifest_path`)
- Create: `app/Scanner/Sbom/ManifestProvider.php`, `app/Scanner/Sbom/FilesystemManifestProvider.php`
- Test: `tests/Unit/Scanner/Sbom/FilesystemManifestProviderTest.php`

**Interfaces:**
- Consumes: `StoreTarget` (has `storeId`, `url`), `ComposerLockParser`, `PackageLockParser`, `Manifest`.
- Produces: `App\Scanner\Sbom\ManifestProvider` interface — `manifestFor(StoreTarget $target): ?Manifest`.
- Produces: `App\Scanner\Sbom\FilesystemManifestProvider implements ManifestProvider` — `__construct(ComposerLockParser $composer, PackageLockParser $npm, string $basePath)`. Looks for `{basePath}/{storeId}/composer.lock` and `{basePath}/{storeId}/package-lock.json`; parses whichever exist and returns a `Manifest` of the union. Returns `null` when NEITHER file exists (the "no manifest → clean skip, never a false clean" fallback).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Sbom/FilesystemManifestProviderTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Sbom\FilesystemManifestProvider;
use App\Scanner\Sbom\PackageLockParser;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class FilesystemManifestProviderTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/sbom-test-'.getmypid();
        @mkdir($this->base.'/7', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->base.'/7/*') ?: []);
        @rmdir($this->base.'/7');
        @rmdir($this->base);
    }

    private function provider(): FilesystemManifestProvider
    {
        return new FilesystemManifestProvider(new ComposerLockParser(), new PackageLockParser(), $this->base);
    }

    public function test_reads_both_lockfiles_for_the_store(): void
    {
        file_put_contents($this->base.'/7/composer.lock', json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]));
        file_put_contents($this->base.'/7/package-lock.json', json_encode([
            'lockfileVersion' => 3,
            'packages' => ['node_modules/lodash' => ['version' => '4.17.20']],
        ]));

        $manifest = $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));

        $this->assertNotNull($manifest);
        $this->assertCount(1, $manifest->packagesFor(Ecosystem::Composer));
        $this->assertSame('acme/orm', $manifest->packagesFor(Ecosystem::Composer)[0]->name);
        $this->assertCount(1, $manifest->packagesFor(Ecosystem::Npm));
        $this->assertSame('lodash', $manifest->packagesFor(Ecosystem::Npm)[0]->name);
    }

    public function test_returns_null_when_no_lockfiles_present(): void
    {
        $manifest = $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));
        $this->assertNull($manifest);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/FilesystemManifestProviderTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Add config, interface, and implementation**

Modify `config/scanner.php` — add this entry inside the returned array (after the existing keys):
```php
    // Base directory where the control-plane stages each store's lockfiles,
    // as {manifest_path}/{store_id}/composer.lock and .../package-lock.json.
    'manifest_path' => env('SCANNER_MANIFEST_PATH', storage_path('app/manifests')),
```

Create `app/Scanner/Sbom/ManifestProvider.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\StoreTarget;

interface ManifestProvider
{
    /**
     * The store's dependency manifest, or null when none is available
     * (SBOM checks then cleanly no-op — they never report a false "clean").
     */
    public function manifestFor(StoreTarget $target): ?Manifest;
}
```

Create `app/Scanner/Sbom/FilesystemManifestProvider.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\StoreTarget;

/**
 * Reads lockfiles the control-plane has staged per store on local disk. Thin
 * filesystem glue over the (unit-tested) parsers; the null-when-absent path is
 * what keeps a manifest-less store from being reported as audited-clean.
 */
class FilesystemManifestProvider implements ManifestProvider
{
    public function __construct(
        private ComposerLockParser $composer,
        private PackageLockParser $npm,
        private string $basePath,
    ) {}

    public function manifestFor(StoreTarget $target): ?Manifest
    {
        $dir = rtrim($this->basePath, '/')."/{$target->storeId}";

        $packages = [];
        $found = false;

        $composerLock = "{$dir}/composer.lock";
        if (is_file($composerLock)) {
            $found = true;
            $packages = array_merge($packages, $this->composer->parse((string) file_get_contents($composerLock)));
        }

        $packageLock = "{$dir}/package-lock.json";
        if (is_file($packageLock)) {
            $found = true;
            $packages = array_merge($packages, $this->npm->parse((string) file_get_contents($packageLock)));
        }

        return $found ? new Manifest($packages) : null;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Sbom/FilesystemManifestProviderTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner config
git add -A
git commit -m "feat: add ManifestProvider seam + FilesystemManifestProvider"
```

---

### Task 5: AdvisoryRepository read path (forPackage → CachedAdvisory[])

**Files:**
- Create: `app/Scanner/Advisories/CachedAdvisory.php`
- Modify: `app/Scanner/Advisories/AdvisoryRepository.php`
- Test: `tests/Feature/Scanner/Advisories/AdvisoryForPackageTest.php`

**Interfaces:**
- Consumes: `App\Models\Advisory` (table `advisory_cache`), `Ecosystem`, `VersionRange`.
- Produces: `App\Scanner\Advisories\CachedAdvisory` readonly `{ int $id, string $externalId, ?string $severity, ?string $cvss, ?string $summary, string[] $references, VersionRange[] $ranges, string[] $fixedVersions }`.
- Produces: `AdvisoryRepository::forPackage(Ecosystem $ecosystem, string $package): CachedAdvisory[]` — returns every cached advisory for `(ecosystem, package)`, hydrating the stored `affected_ranges` json (`[{introduced,fixed,fixed_inclusive}]`) back into `VersionRange` objects (missing keys default to `null`/`false`). Existing `upsert()` is unchanged.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Advisories/AdvisoryForPackageTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Versions\Ecosystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvisoryForPackageTest extends TestCase
{
    use RefreshDatabase;

    private function seed(array $overrides = []): Advisory
    {
        return Advisory::create(array_merge([
            'source' => 'osv',
            'external_id' => 'GHSA-abcd',
            'ecosystem' => 'composer',
            'package' => 'acme/orm',
            'affected_ranges' => [['introduced' => '1.0.0', 'fixed' => '1.5.0', 'fixed_inclusive' => false]],
            'fixed_versions' => ['1.5.0'],
            'severity' => 'high',
            'cvss' => 'CVSS:3.1/AV:N',
            'summary' => 'SQLi',
            'references' => ['https://example.test/adv'],
            'synced_at' => now(),
        ], $overrides));
    }

    public function test_hydrates_matching_rows_into_cached_advisories(): void
    {
        $row = $this->seed();

        $result = (new AdvisoryRepository())->forPackage(Ecosystem::Composer, 'acme/orm');

        $this->assertCount(1, $result);
        $adv = $result[0];
        $this->assertSame($row->id, $adv->id);
        $this->assertSame('GHSA-abcd', $adv->externalId);
        $this->assertSame('high', $adv->severity);
        $this->assertSame(['1.5.0'], $adv->fixedVersions);
        $this->assertSame(['https://example.test/adv'], $adv->references);
        $this->assertCount(1, $adv->ranges);
        $this->assertSame('1.0.0', $adv->ranges[0]->introduced);
        $this->assertSame('1.5.0', $adv->ranges[0]->fixed);
        $this->assertFalse($adv->ranges[0]->fixedInclusive);
    }

    public function test_hydrates_open_lower_bound_and_inclusive_fixed(): void
    {
        $this->seed([
            'external_id' => 'GHSA-open',
            'affected_ranges' => [['fixed' => '2.0.0', 'fixed_inclusive' => true]],
        ]);

        $adv = (new AdvisoryRepository())->forPackage(Ecosystem::Composer, 'acme/orm');
        $range = collect($adv)->firstWhere('externalId', 'GHSA-open')->ranges[0];

        $this->assertNull($range->introduced);      // missing 'introduced' -> null lower bound
        $this->assertSame('2.0.0', $range->fixed);
        $this->assertTrue($range->fixedInclusive);
    }

    public function test_filters_by_ecosystem_and_package(): void
    {
        $this->seed();                                            // composer acme/orm
        $this->seed(['external_id' => 'GHSA-npm', 'ecosystem' => 'npm', 'package' => 'acme/orm']);
        $this->seed(['external_id' => 'GHSA-other', 'package' => 'acme/http']);

        $result = (new AdvisoryRepository())->forPackage(Ecosystem::Composer, 'acme/orm');

        $this->assertCount(1, $result);
        $this->assertSame('GHSA-abcd', $result[0]->externalId);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisoryForPackageTest.php`
Expected: FAIL — `Error: Call to undefined method ...::forPackage()` (and `CachedAdvisory` not found).

- [ ] **Step 3: Create CachedAdvisory and add forPackage**

Create `app/Scanner/Advisories/CachedAdvisory.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\VersionRange;

final readonly class CachedAdvisory
{
    /**
     * @param  string[]  $references
     * @param  VersionRange[]  $ranges
     * @param  string[]  $fixedVersions
     */
    public function __construct(
        public int $id,
        public string $externalId,
        public ?string $severity,
        public ?string $cvss,
        public ?string $summary,
        public array $references,
        public array $ranges,
        public array $fixedVersions,
    ) {}
}
```

Modify `app/Scanner/Advisories/AdvisoryRepository.php` — add imports at the top and the `forPackage` method. Final file:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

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

    /**
     * @return CachedAdvisory[]
     */
    public function forPackage(Ecosystem $ecosystem, string $package): array
    {
        return Advisory::query()
            ->where('ecosystem', $ecosystem->value)
            ->where('package', $package)
            ->get()
            ->map(fn (Advisory $row) => new CachedAdvisory(
                id: $row->id,
                externalId: $row->external_id,
                severity: $row->severity,
                cvss: $row->cvss,
                summary: $row->summary,
                references: $row->references ?? [],
                ranges: array_map(
                    fn (array $r) => new VersionRange(
                        $r['introduced'] ?? null,
                        $r['fixed'] ?? null,
                        $r['fixed_inclusive'] ?? false,
                    ),
                    $row->affected_ranges ?? [],
                ),
                fixedVersions: $row->fixed_versions ?? [],
            ))
            ->all();
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Advisories/AdvisoryForPackageTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add AdvisoryRepository::forPackage read/hydration path + CachedAdvisory"
```

---

### Task 6: FindingData.advisoryId + ScanRunner persists advisory_id

**Files:**
- Modify: `app/Scanner/FindingData.php`
- Modify: `app/Scanner/ScanRunner.php`
- Test: `tests/Feature/Scanner/ScanRunnerAdvisoryIdTest.php`

**Interfaces:**
- Produces: `App\Scanner\FindingData` gains a trailing optional param `?int $advisoryId = null` (all existing 5-arg constructions remain valid).
- Produces: `ScanRunner::persist()` writes `'advisory_id' => $f->advisoryId` onto the `findings` row (null for non-SBOM findings). No signature change; behavior additive.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/ScanRunnerAdvisoryIdTest.php`:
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
use Tests\TestCase;

class ScanRunnerAdvisoryIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_persists_advisory_id_from_finding(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = Scan::create(['store_id' => $store->id, 'trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check {
            public function key(): string
            {
                return 'composer_audit';
            }

            public function appliesTo(StoreTarget $target): bool
            {
                return true;
            }

            public function run(StoreTarget $target): array
            {
                return [new FindingData('composer_audit', Severity::High, 'Vulnerable dep', ['x' => 1], 'pkg@1.0:GHSA-1', 42)];
            }
        };

        (new ScanRunner([$check]))->run(new StoreTarget($store->id, 'https://shop.test'), $scan);

        $this->assertDatabaseHas('findings', [
            'scan_id' => $scan->id,
            'check_key' => 'composer_audit',
            'advisory_id' => 42,
        ]);
    }

    public function test_non_sbom_finding_has_null_advisory_id(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = Scan::create(['store_id' => $store->id, 'trigger' => 'on_demand', 'status' => 'queued']);

        $check = new class implements Check {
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
                return [new FindingData('security_headers', Severity::Low, 'Missing header', [], 'csp')];
            }
        };

        (new ScanRunner([$check]))->run(new StoreTarget($store->id, 'https://shop.test'), $scan);

        $this->assertDatabaseHas('findings', ['check_key' => 'security_headers', 'advisory_id' => null]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanRunnerAdvisoryIdTest.php`
Expected: FAIL — `advisory_id` is 42 expected but column persisted as null (`assertDatabaseHas` fails on the first test) because `persist()` does not yet write it.

- [ ] **Step 3: Add the field and persist it**

Modify `app/Scanner/FindingData.php` — add the trailing param. Final file:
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
        public ?int $advisoryId = null,
    ) {}
}
```

Modify `app/Scanner/ScanRunner.php` — add `'advisory_id'` to the `persist()` create array. The updated method:
```php
    private function persist(StoreTarget $target, Scan $scan, FindingData $f): void
    {
        $scan->findings()->create([
            'store_id' => $target->storeId,
            'check_key' => $f->checkKey,
            'severity' => $f->severity,
            'title' => $f->title,
            'detail' => $f->detail,
            'advisory_id' => $f->advisoryId,
            'fingerprint' => sha1($f->checkKey.'|'.$target->url.'|'.$f->identity),
            'first_seen_at' => now(),
        ]);
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/ScanRunnerAdvisoryIdTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Run the full suite (regression check — Plan 1 & 2 must stay green)**

Run: `./vendor/bin/phpunit`
Expected: PASS — all prior tests (51) plus the new ones. FindingData's new optional param must not have broken any existing check.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: thread advisory_id from FindingData through ScanRunner persistence"
```

---

### Task 7: SbomAuditCheck base + ComposerAuditCheck + wiring

**Files:**
- Create: `app/Scanner/Checks/SbomAuditCheck.php`, `app/Scanner/Checks/ComposerAuditCheck.php`
- Modify: `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Checks/ComposerAuditCheckTest.php`

**Interfaces:**
- Consumes: `ManifestProvider`, `AdvisoryRepository::forPackage()` → `CachedAdvisory[]`, `VersionMatcher::isAffected()`, `Manifest::packagesFor()`, `FindingData` (with `advisoryId`), `Severity`, `Ecosystem`.
- Produces: `App\Scanner\Checks\SbomAuditCheck` abstract `implements Check` — `__construct(ManifestProvider $manifests, AdvisoryRepository $advisories, VersionMatcher $matcher)`; `appliesTo()` returns `true`; `run()` loads the manifest (null → `[]`), and for each package of `ecosystem()` matched by any of its advisories emits a `FindingData(key(), severityOf(advisory), "Vulnerable dependency: {name} {version} ({externalId})", detail[], identity="{name}@{version}:{externalId}", advisory->id)`. Abstract `key(): string` and `ecosystem(): Ecosystem`.
- Produces: `App\Scanner\Checks\ComposerAuditCheck extends SbomAuditCheck` — `key()='composer_audit'`, `ecosystem()=Ecosystem::Composer`.
- Produces: `ScannerServiceProvider` MODIFY — bind `ManifestProvider`→`FilesystemManifestProvider` (constructed with the two parsers + `config('scanner.manifest_path')`); add `ComposerAuditCheck::class` to `CHECKS`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/ComposerAuditCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Checks\ComposerAuditCheck;
use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\Package;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComposerAuditCheckTest extends TestCase
{
    use RefreshDatabase;

    private function matcher(): VersionMatcher
    {
        return new VersionMatcher(new ComposerVersionComparator(), new NpmVersionComparator());
    }

    private function providerFor(Package ...$packages): ManifestProvider
    {
        return new class(new Manifest($packages)) implements ManifestProvider {
            public function __construct(private Manifest $manifest) {}

            public function manifestFor(StoreTarget $target): ?Manifest
            {
                return $this->manifest;
            }
        };
    }

    private function seedAdvisory(): Advisory
    {
        return Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-orm',
            'ecosystem' => 'composer',
            'package' => 'acme/orm',
            'affected_ranges' => [['introduced' => '1.0.0', 'fixed' => '1.5.0', 'fixed_inclusive' => false]],
            'fixed_versions' => ['1.5.0'],
            'severity' => 'high',
            'cvss' => null,
            'summary' => 'SQL injection',
            'references' => ['https://example.test/orm'],
            'synced_at' => now(),
        ]);
    }

    public function test_flags_a_vulnerable_composer_package_and_links_the_advisory(): void
    {
        $advisory = $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Composer, 'acme/orm', '1.2.0')),
            new AdvisoryRepository(),
            $this->matcher(),
        );

        $findings = $check->run(new StoreTarget(7, 'https://shop.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('composer_audit', $findings[0]->checkKey);
        $this->assertSame('high', $findings[0]->severity->value);
        $this->assertSame($advisory->id, $findings[0]->advisoryId);
        $this->assertSame('acme/orm', $findings[0]->detail['package']);
        $this->assertSame('1.2.0', $findings[0]->detail['version']);
        $this->assertSame('GHSA-orm', $findings[0]->detail['advisory']);
        $this->assertStringContainsString('acme/orm', $findings[0]->title);
    }

    public function test_does_not_flag_a_patched_version(): void
    {
        $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Composer, 'acme/orm', '1.5.0')), // == fixed, exclusive
            new AdvisoryRepository(),
            $this->matcher(),
        );

        $this->assertSame([], $check->run(new StoreTarget(7, 'https://shop.test')));
    }

    public function test_ignores_npm_packages(): void
    {
        $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Npm, 'acme/orm', '1.2.0')),
            new AdvisoryRepository(),
            $this->matcher(),
        );

        $this->assertSame([], $check->run(new StoreTarget(7, 'https://shop.test')));
    }

    public function test_null_manifest_yields_no_findings(): void
    {
        $this->seedAdvisory();
        $provider = new class implements ManifestProvider {
            public function manifestFor(StoreTarget $target): ?Manifest
            {
                return null;
            }
        };
        $check = new ComposerAuditCheck($provider, new AdvisoryRepository(), $this->matcher());

        $this->assertSame([], $check->run(new StoreTarget(7, 'https://shop.test')));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/ComposerAuditCheckTest.php`
Expected: FAIL — `Class "App\Scanner\Checks\ComposerAuditCheck" not found`.

- [ ] **Step 3: Write the base check and the composer subclass**

Create `app/Scanner/Checks/SbomAuditCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionMatcher;

abstract class SbomAuditCheck implements Check
{
    public function __construct(
        protected ManifestProvider $manifests,
        protected AdvisoryRepository $advisories,
        protected VersionMatcher $matcher,
    ) {}

    abstract public function key(): string;

    abstract protected function ecosystem(): Ecosystem;

    public function appliesTo(StoreTarget $target): bool
    {
        // Always applicable in principle. A store with no manifest is handled
        // as a clean no-op inside run() (no findings) rather than skipped here,
        // so the check is never the reason a real vulnerability goes unlooked.
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $manifest = $this->manifests->manifestFor($target);
        if ($manifest === null) {
            return [];
        }

        $findings = [];

        foreach ($manifest->packagesFor($this->ecosystem()) as $package) {
            foreach ($this->advisories->forPackage($this->ecosystem(), $package->name) as $advisory) {
                if (! $this->matcher->isAffected($this->ecosystem(), $package->version, $advisory->ranges)) {
                    continue;
                }

                $findings[] = new FindingData(
                    $this->key(),
                    $this->severityOf($advisory->severity),
                    "Vulnerable dependency: {$package->name} {$package->version} ({$advisory->externalId})",
                    [
                        'package' => $package->name,
                        'version' => $package->version,
                        'advisory' => $advisory->externalId,
                        'severity' => $advisory->severity,
                        'cvss' => $advisory->cvss,
                        'summary' => $advisory->summary,
                        'fixed_versions' => $advisory->fixedVersions,
                        'references' => $advisory->references,
                    ],
                    "{$package->name}@{$package->version}:{$advisory->externalId}",
                    $advisory->id,
                );
            }
        }

        return $findings;
    }

    private function severityOf(?string $severity): Severity
    {
        return match (strtolower((string) $severity)) {
            'critical' => Severity::Critical,
            'high' => Severity::High,
            'moderate', 'medium' => Severity::Medium,
            'low' => Severity::Low,
            'info' => Severity::Info,
            default => Severity::Medium,
        };
    }
}
```

Create `app/Scanner/Checks/ComposerAuditCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Versions\Ecosystem;

class ComposerAuditCheck extends SbomAuditCheck
{
    public function key(): string
    {
        return 'composer_audit';
    }

    protected function ecosystem(): Ecosystem
    {
        return Ecosystem::Composer;
    }
}
```

Modify `app/Scanner/ScannerServiceProvider.php` — add imports, register the check, and bind the provider. Add to the imports block:
```php
use App\Scanner\Checks\ComposerAuditCheck;
use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Sbom\FilesystemManifestProvider;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\PackageLockParser;
```
Add `ComposerAuditCheck::class` to the `CHECKS` constant array (after `ExposedPathsCheck::class`). Add inside `register()` (alongside the existing bindings):
```php
        // SBOM manifest source.
        $this->app->bind(ManifestProvider::class, fn () => new FilesystemManifestProvider(
            new ComposerLockParser(),
            new PackageLockParser(),
            config('scanner.manifest_path'),
        ));
```

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/ComposerAuditCheckTest.php`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add SbomAuditCheck base + ComposerAuditCheck + manifest wiring"
```

---

### Task 8: NpmAuditCheck + wiring + full-suite green

**Files:**
- Create: `app/Scanner/Checks/NpmAuditCheck.php`
- Modify: `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Checks/NpmAuditCheckTest.php`

**Interfaces:**
- Produces: `App\Scanner\Checks\NpmAuditCheck extends SbomAuditCheck` — `key()='npm_audit'`, `ecosystem()=Ecosystem::Npm`. All matching/finding logic inherited from `SbomAuditCheck`.
- Produces: `ScannerServiceProvider` MODIFY — add `NpmAuditCheck::class` to `CHECKS`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/NpmAuditCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Checks\NpmAuditCheck;
use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\Package;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NpmAuditCheckTest extends TestCase
{
    use RefreshDatabase;

    private function check(Package ...$packages): NpmAuditCheck
    {
        $provider = new class(new Manifest($packages)) implements ManifestProvider {
            public function __construct(private Manifest $manifest) {}

            public function manifestFor(StoreTarget $target): ?Manifest
            {
                return $this->manifest;
            }
        };

        return new NpmAuditCheck(
            $provider,
            new AdvisoryRepository(),
            new VersionMatcher(new ComposerVersionComparator(), new NpmVersionComparator()),
        );
    }

    private function seedNpmAdvisory(): void
    {
        Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-lodash',
            'ecosystem' => 'npm',
            'package' => 'lodash',
            'affected_ranges' => [['introduced' => '0', 'fixed' => '4.17.21', 'fixed_inclusive' => false]],
            'fixed_versions' => ['4.17.21'],
            'severity' => 'critical',
            'cvss' => null,
            'summary' => 'Prototype pollution',
            'references' => [],
            'synced_at' => now(),
        ]);
    }

    public function test_flags_vulnerable_npm_package(): void
    {
        $this->seedNpmAdvisory();

        $findings = $this->check(new Package(Ecosystem::Npm, 'lodash', '4.17.20'))
            ->run(new StoreTarget(7, 'https://shop.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('npm_audit', $findings[0]->checkKey);
        $this->assertSame('critical', $findings[0]->severity->value);
        $this->assertSame('lodash', $findings[0]->detail['package']);
    }

    public function test_patched_npm_version_not_flagged(): void
    {
        $this->seedNpmAdvisory();

        $findings = $this->check(new Package(Ecosystem::Npm, 'lodash', '4.17.21'))
            ->run(new StoreTarget(7, 'https://shop.test'));

        $this->assertSame([], $findings);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/NpmAuditCheckTest.php`
Expected: FAIL — `Class "App\Scanner\Checks\NpmAuditCheck" not found`.

- [ ] **Step 3: Write NpmAuditCheck and register it**

Create `app/Scanner/Checks/NpmAuditCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Versions\Ecosystem;

class NpmAuditCheck extends SbomAuditCheck
{
    public function key(): string
    {
        return 'npm_audit';
    }

    protected function ecosystem(): Ecosystem
    {
        return Ecosystem::Npm;
    }
}
```

Modify `app/Scanner/ScannerServiceProvider.php` — add the import `use App\Scanner\Checks\NpmAuditCheck;` and add `NpmAuditCheck::class` to the `CHECKS` constant array (after `ComposerAuditCheck::class`).

- [ ] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/NpmAuditCheckTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Run the full suite**

Run: `./vendor/bin/phpunit`
Expected: PASS — all Plan 1 + Plan 2 tests plus every SBOM test added in Tasks 1–8. Confirm both new checks are picked up by the tagged `scanner.checks` (no container resolution error).

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner
git add -A
git commit -m "feat: add NpmAuditCheck and register SBOM checks in the scanner"
```

---

## Self-Review

**Spec coverage (against `2026-07-11-ecommerce-security-scanner-design.md`):**
- §6 Tier-2 `composer_audit`, `npm_audit` ("lockfile → advisory_cache → VersionMatcher") → Tasks 7–8 implement exactly this pipeline over Task 5's read path. ✔
- §7 Manifest Acquisition — `ManifestProvider` interface with `manifestFor(Store): ?Manifest`, control-plane primary source, null fallback that skips cleanly (never a false "clean") → Tasks 1–4. `outdated_runtime` (also Tier-2) is a passive banner-parsing check, NOT lockfile-based; it belongs with the passive check deepening and is **deferred to Plan 3b** (documented below), not silently dropped. ✔
- §8 Vuln Matching — reuses the Plan 2 `VersionMatcher` per ecosystem; no new matching logic, so no new correctness risk. ✔
- §5 Data model — `findings.advisory_id` now populated (Task 6); `advisory_cache` read path added (Task 5). ✔
- §10 Error handling — parser returns `[]` on bad JSON (a garbled lockfile is "no packages", surfaced by the coverage footer later, not a crash); genuine check exceptions still surface via the existing `ScanRunner` per-check `try/catch` as `error` findings; the one deliberate degrade (unparseable version → not-affected) lives in `VersionMatcher` and is already commented. ✔

**Placeholder scan:** No TBD/TODO. Every code and test step is complete and runnable. ✔

**Type consistency:**
- `Package(Ecosystem, name, version)` and `Manifest::packagesFor(Ecosystem): Package[]` used identically in Tasks 1, 4, 7, 8. ✔
- `ManifestProvider::manifestFor(StoreTarget): ?Manifest` consistent across the interface (Task 4), the filesystem impl, the fakes, and the checks. ✔
- `AdvisoryRepository::forPackage(Ecosystem, string): CachedAdvisory[]` defined in Task 5, consumed unchanged in Task 7's base check. ✔
- `CachedAdvisory{ id, externalId, severity, cvss, summary, references, ranges, fixedVersions }` — fields read in `SbomAuditCheck::run()` match the constructor. ✔
- `FindingData(..., ?int $advisoryId = null)` — 6th arg supplied by SBOM checks (Task 7/8), omitted everywhere else; `ScanRunner::persist()` reads `$f->advisoryId` (Task 6). ✔
- `VersionMatcher::isAffected(Ecosystem, string, VersionRange[])` — called with `$advisory->ranges` (a `VersionRange[]`), matching Plan 2's signature. ✔

**Deferred to Plan 3b / later (intentional, NOT blockers):**
- `outdated_runtime` (disclosed PHP/nginx/framework banner versions → CVEs) — a passive check, not lockfile SBOM; pairs naturally with the Tier-1 passive-check deepening (Plan 1b/3b).
- Real control-plane manifest fetch (git artifact / build store) behind `ManifestProvider` — `FilesystemManifestProvider` is the v1 seam reading pre-staged lockfiles; a control-plane-API provider can be added behind the same interface.
- `findings.advisory_id` real FK constraint to `advisory_cache` — the column is now populated; adding the DB-level FK (a SQLite table rebuild) is deferred with the other schema-hardening items from Plan 1/2's final reviews.
- Deduping identical advisories reported by multiple sources (OSV vs GitHub vs NVD) once Plan 2b adds those sources — today only OSV populates the cache, so no cross-source duplicate findings yet.
- `composer.lock` `dev` packages are included in the audit; if owners want prod-only auditing, add a `packages-dev` filter toggle later.
