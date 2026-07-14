# Scanner PCI Payment-Page Checks (Phase 5) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add the Tier-3 anti-Magecart / PCI 6.4.3 & 11.6.1 checks that inspect each store's checkout page for third-party script risk — inventory, missing SRI, a weak/missing CSP, and cross-scan script drift — via one consolidated `PaymentPageCheck`.

**Architecture:** A `CheckoutPageResolver` turns a `StoreTarget` into the store's checkout URL (configurable path, per-store override, `''` disables). One `PaymentPageCheck` (registered like the other checks) fetches that URL once via `Prober`, parses `<script>` tags with a pure `PaymentPageParser` (PHP `DOMDocument`), classifies third-party scripts (host ≠ checkout host, not in a config allowlist), and emits findings tagged with the four catalog `check_key`s: `payment_script_inventory` (Info), `payment_script_sri` (Medium), `payment_page_csp` (High), `external_script_drift` (High). Drift compares the current third-party script set to the store's previous completed scan's inventory findings — reusing scan history (Phase 7 pattern), no new table.

**Tech Stack:** PHP 8.4, Laravel 13, PHPUnit 12, SQLite in-memory for feature tests, `Http::fake()` fixtures (no network), built-in `DOMDocument` (no new dependency). Reuses `Check`/`Prober`/`ScanRunner`/`FindingData`/`Severity` and the Phase 7 `Remediation` map.

## Global Constraints

- **PHP 8.4+, Laravel 13.x, PHPUnit 12.** `declare(strict_types=1);` in every module file.
- **Check code under `App\Scanner\Checks\`**, payment helpers under `App\Scanner\Checks\Payment\`. Reuse existing `App\Scanner\Contracts\Check`, `Prober`, `FindingData`, `Severity`, `StoreTarget`, `App\Models\{Scan,Finding,StoreScanSetting}`, and `App\Scanner\Reporting\Remediation` — do NOT duplicate them.
- **Passive & read-only.** A single `GET` of the checkout page per scan; no script bodies fetched, no active payloads. All HTML/attribute content is treated as untrusted data (parsed, never executed/rendered raw).
- **One consolidated check.** `PaymentPageCheck` (key `payment_page`) fetches + parses once and emits the four catalog `check_key`s. Do NOT create four separate check classes.
- **Never a silent gap.** An unreachable/misconfigured checkout URL emits a surfaced Error finding (`check_key=payment_page`), not a silent skip. A store with `checkout_path=''` is a deliberate skip (`appliesTo` false).
- **Third-party rule.** A `<script src>` is third-party iff its resolved host is non-null AND ≠ the checkout host AND ∉ `config('scanner.first_party_hosts')`. A relative `src` (no host) is first-party.
- **Malformed HTML never crashes.** `DOMDocument` parses with libxml internal errors suppressed.
- **Drift is computed, not persisted** — compared against the previous completed scan's `payment_script_inventory` findings; no new table.
- **PSR-12 (Pint).** Before each commit run `./vendor/bin/pint app/Scanner config database` AND `./vendor/bin/pint tests`, then verify `./vendor/bin/pint --test`. The preset drops parens from zero-arg `new` in test code. Test helpers must not be named `run()`.

## File Structure

- `config/scanner.php` — MODIFY: add `checkout_path` + `first_party_hosts`.
- `database/migrations/2026_07_14_000001_add_checkout_path_to_store_scan_settings.php` — nullable `checkout_path`.
- `app/Models/StoreScanSetting.php` — MODIFY: add `checkout_path` to `$fillable`.
- `app/Scanner/Checks/Payment/CheckoutPageResolver.php` — `resolve(StoreTarget): ?string`.
- `app/Scanner/Checks/Payment/ScriptTag.php` — readonly `{ string $src, ?string $integrity }`.
- `app/Scanner/Checks/Payment/PaymentPageParser.php` — `parse(string $html): ScriptTag[]`.
- `app/Scanner/Checks/PaymentPageCheck.php` — the check (inventory/SRI/CSP in Task 4, drift in Task 5).
- `app/Scanner/ScannerServiceProvider.php` — MODIFY: register `PaymentPageCheck` in `CHECKS`.
- `app/Scanner/Reporting/Remediation.php` — MODIFY: add the four new keys.

---

### Task 1: Config + checkout_path migration

**Files:**
- Modify: `config/scanner.php`, `app/Models/StoreScanSetting.php`
- Create: `database/migrations/2026_07_14_000001_add_checkout_path_to_store_scan_settings.php`
- Test: `tests/Feature/Scanner/Checks/Payment/CheckoutSettingsTest.php`

**Interfaces:**
- Produces: `config('scanner.checkout_path')` (default `'/checkout'`) and `config('scanner.first_party_hosts')` (default `[]`, comma-env-driven).
- Produces: a migration adding nullable `checkout_path` string to `store_scan_settings`; `StoreScanSetting.$fillable` includes `checkout_path`.

- [x] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/Payment/CheckoutSettingsTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks\Payment;

use App\Models\Store;
use App\Models\StoreScanSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_path_is_fillable_and_persists(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '/pay']);

        $this->assertSame('/pay', StoreScanSetting::first()->checkout_path);
    }

    public function test_config_defaults(): void
    {
        $this->assertSame('/checkout', config('scanner.checkout_path'));
        $this->assertSame([], config('scanner.first_party_hosts'));
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/Payment/CheckoutSettingsTest.php`
Expected: FAIL — `checkout_path` not fillable/column missing; config keys absent.

- [x] **Step 3: Add config, migration, and fillable**

Edit `config/scanner.php` — add inside the returned array (after the existing keys):
```php
    // Path of the checkout/payment page to inspect for PCI payment-page checks.
    // A per-store override lives in store_scan_settings.checkout_path; '' disables the checks.
    'checkout_path' => env('SCANNER_CHECKOUT_PATH', '/checkout'),

    // Hosts to treat as first-party (e.g. your own CDN) so their scripts aren't flagged third-party.
    'first_party_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SCANNER_FIRST_PARTY_HOSTS', '')),
    ))),
```

Create `database/migrations/2026_07_14_000001_add_checkout_path_to_store_scan_settings.php`:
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
            $table->string('checkout_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_scan_settings', function (Blueprint $table) {
            $table->dropColumn('checkout_path');
        });
    }
};
```

Edit `app/Models/StoreScanSetting.php` — add `checkout_path` to `$fillable`. The updated `$fillable`:
```php
    protected $fillable = ['store_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source', 'checkout_path'];
```

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/Payment/CheckoutSettingsTest.php`
Expected: PASS (2 tests).

- [x] **Step 5: Confirm the migration applies cleanly**

Run: `php artisan migrate:fresh 2>&1 | tail -3`
Expected: all migrations run without error.

- [x] **Step 6: Commit**

```bash
./vendor/bin/pint app/Models config database tests
git add -A
git commit -m "feat: add checkout_path setting + first_party_hosts config for PCI checks"
```

---

### Task 2: CheckoutPageResolver

**Files:**
- Create: `app/Scanner/Checks/Payment/CheckoutPageResolver.php`
- Test: `tests/Feature/Scanner/Checks/Payment/CheckoutPageResolverTest.php`

**Interfaces:**
- Consumes: `App\Models\StoreScanSetting`, `App\Scanner\StoreTarget`, `config('scanner.checkout_path')`.
- Produces: `App\Scanner\Checks\Payment\CheckoutPageResolver::resolve(StoreTarget $target): ?string`. Effective path = the store's `checkout_path` when that column is non-null, else the config default. Returns `null` when the effective path is `''` (disabled). Otherwise `rtrim($target->url, '/').'/'.ltrim($path, '/')`.

- [x] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/Payment/CheckoutPageResolverTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks\Payment;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutPageResolverTest extends TestCase
{
    use RefreshDatabase;

    private function target(Store $store): StoreTarget
    {
        return new StoreTarget($store->id, $store->primary_url);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test/']);
    }

    public function test_uses_config_default_when_no_setting(): void
    {
        $store = $this->store();
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_uses_config_default_when_setting_path_is_null(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => null]);
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_uses_per_store_custom_path(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '/pay/now']);
        $this->assertSame('https://shop.test/pay/now', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_empty_path_disables(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '']);
        $this->assertNull((new CheckoutPageResolver)->resolve($this->target($store)));
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/Payment/CheckoutPageResolverTest.php`
Expected: FAIL — class not found.

- [x] **Step 3: Write CheckoutPageResolver**

Create `app/Scanner/Checks/Payment/CheckoutPageResolver.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

use App\Models\StoreScanSetting;
use App\Scanner\StoreTarget;

class CheckoutPageResolver
{
    public function resolve(StoreTarget $target): ?string
    {
        $setting = StoreScanSetting::query()->where('store_id', $target->storeId)->first();

        $path = $setting?->checkout_path ?? config('scanner.checkout_path', '/checkout');

        if ($path === '') {
            return null;
        }

        return rtrim($target->url, '/').'/'.ltrim($path, '/');
    }
}
```

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/Payment/CheckoutPageResolverTest.php`
Expected: PASS (4 tests).

- [x] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add CheckoutPageResolver (checkout URL or disabled)"
```

---

### Task 3: ScriptTag + PaymentPageParser

**Files:**
- Create: `app/Scanner/Checks/Payment/ScriptTag.php`, `app/Scanner/Checks/Payment/PaymentPageParser.php`
- Test: `tests/Unit/Scanner/Checks/Payment/PaymentPageParserTest.php`

**Interfaces:**
- Produces: `App\Scanner\Checks\Payment\ScriptTag` readonly `{ string $src, ?string $integrity }`.
- Produces: `App\Scanner\Checks\Payment\PaymentPageParser::parse(string $html): ScriptTag[]` — one `ScriptTag` per `<script>` element with a non-empty `src` (via `DOMDocument`, libxml errors suppressed). `integrity` is null when the attribute is absent/empty. Inline scripts (no `src`) are skipped. Empty/garbage HTML yields `[]`, never throws.

- [x] **Step 1: Write the failing test**

Create `tests/Unit/Scanner/Checks/Payment/PaymentPageParserTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks\Payment;

use App\Scanner\Checks\Payment\PaymentPageParser;
use PHPUnit\Framework\TestCase;

class PaymentPageParserTest extends TestCase
{
    public function test_extracts_src_and_integrity_ignoring_inline(): void
    {
        $html = <<<'HTML'
        <html><head>
        <script src="https://cdn.thirdparty.com/pay.js"></script>
        <script src="https://cdn.thirdparty.com/a.js" integrity="sha384-abc"></script>
        <script>console.log('inline')</script>
        </head></html>
        HTML;

        $scripts = (new PaymentPageParser)->parse($html);

        $this->assertCount(2, $scripts);
        $this->assertSame('https://cdn.thirdparty.com/pay.js', $scripts[0]->src);
        $this->assertNull($scripts[0]->integrity);
        $this->assertSame('https://cdn.thirdparty.com/a.js', $scripts[1]->src);
        $this->assertSame('sha384-abc', $scripts[1]->integrity);
    }

    public function test_malformed_html_still_extracts_what_it_can(): void
    {
        $html = '<script src="/x.js"><body><script src="//cdn.x.com/y.js" integrity="sha384-y">';
        $scripts = (new PaymentPageParser)->parse($html);

        $srcs = array_map(fn ($s) => $s->src, $scripts);
        $this->assertContains('/x.js', $srcs);
        $this->assertContains('//cdn.x.com/y.js', $srcs);
    }

    public function test_empty_input_yields_no_scripts(): void
    {
        $this->assertSame([], (new PaymentPageParser)->parse(''));
        $this->assertSame([], (new PaymentPageParser)->parse('   '));
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/Payment/PaymentPageParserTest.php`
Expected: FAIL — classes not found.

- [x] **Step 3: Write ScriptTag and PaymentPageParser**

Create `app/Scanner/Checks/Payment/ScriptTag.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

final readonly class ScriptTag
{
    public function __construct(
        public string $src,
        public ?string $integrity,
    ) {}
}
```

Create `app/Scanner/Checks/Payment/PaymentPageParser.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

use DOMDocument;

class PaymentPageParser
{
    /**
     * @return ScriptTag[]
     */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $scripts = [];

        foreach ($dom->getElementsByTagName('script') as $node) {
            $src = trim($node->getAttribute('src'));
            if ($src === '') {
                continue;
            }

            $integrity = trim($node->getAttribute('integrity'));
            $scripts[] = new ScriptTag($src, $integrity === '' ? null : $integrity);
        }

        return $scripts;
    }
}
```

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Unit/Scanner/Checks/Payment/PaymentPageParserTest.php`
Expected: PASS (3 tests).

- [x] **Step 5: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add PaymentPageParser (DOMDocument script extraction) + ScriptTag"
```

---

### Task 4: PaymentPageCheck — inventory + SRI + CSP + wiring

**Files:**
- Create: `app/Scanner/Checks/PaymentPageCheck.php`
- Modify: `app/Scanner/ScannerServiceProvider.php`
- Test: `tests/Feature/Scanner/Checks/PaymentPageCheckTest.php`

**Interfaces:**
- Consumes: `CheckoutPageResolver`, `Prober`, `PaymentPageParser`, `config('scanner.first_party_hosts')`, `FindingData`, `Severity`.
- Produces: `App\Scanner\Checks\PaymentPageCheck implements Check` — `key()='payment_page'`; `appliesTo` = `resolver->resolve(target) !== null`; `run` fetches the checkout URL once, emits: an **Error** finding (`payment_page`, identity `checkout_unreachable`) when the response is not successful; **`payment_script_inventory`** (Info, identity=src, `detail={src,integrity}`) per third-party script; **`payment_script_sri`** (Medium, identity=src) per third-party script with null integrity; **`payment_page_csp`** (High, identity `payment_page_csp`) when the checkout CSP is missing or its effective script directive is absent / contains `'unsafe-inline'` / contains a bare `*`. Third-party = resolved host non-null, ≠ checkout host, ∉ `first_party_hosts`.
- Produces: `PaymentPageCheck::class` appended to `ScannerServiceProvider::CHECKS`.

- [x] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/PaymentPageCheckTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentPageCheckTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT_HTML = <<<'HTML'
    <html><head>
    <script src="https://cdn.thirdparty.com/pay.js"></script>
    <script src="https://cdn.thirdparty.com/a.js" integrity="sha384-abc"></script>
    <script src="/js/app.js"></script>
    </head></html>
    HTML;

    private function check(): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
    }

    private function fakeCheckout(string $csp = "script-src 'self'"): void
    {
        Http::fake([
            'https://shop.test/checkout' => Http::response(self::CHECKOUT_HTML, 200, ['Content-Security-Policy' => $csp]),
        ]);
    }

    private function keys(array $findings): array
    {
        return array_map(fn ($f) => $f->checkKey, $findings);
    }

    public function test_reports_third_party_inventory_and_missing_sri(): void
    {
        $this->fakeCheckout();
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        // Two third-party scripts inventoried; the relative /js/app.js is first-party (ignored).
        $inventory = array_filter($findings, fn ($f) => $f->checkKey === 'payment_script_inventory');
        $this->assertCount(2, $inventory);

        // Only pay.js lacks integrity → one SRI finding.
        $sri = array_filter($findings, fn ($f) => $f->checkKey === 'payment_script_sri');
        $this->assertCount(1, $sri);
        $this->assertSame('payment_script_sri', array_values($sri)[0]->checkKey);
        $this->assertStringContainsString('pay.js', array_values($sri)[0]->title);
    }

    public function test_first_party_allowlist_excludes_a_host(): void
    {
        config(['scanner.first_party_hosts' => ['cdn.thirdparty.com']]);
        $this->fakeCheckout();
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_script_inventory', $this->keys($findings));
    }

    public function test_weak_csp_is_flagged_strict_csp_is_not(): void
    {
        $store = $this->store();

        $this->fakeCheckout("script-src 'self' 'unsafe-inline'");
        $weak = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertContains('payment_page_csp', $this->keys($weak));

        $this->fakeCheckout("default-src 'self'; script-src 'self'");
        $strict = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertNotContains('payment_page_csp', $this->keys($strict));
    }

    public function test_missing_csp_is_flagged(): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response(self::CHECKOUT_HTML, 200)]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertContains('payment_page_csp', $this->keys($findings));
    }

    public function test_unreachable_checkout_emits_error_finding(): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response('nope', 404)]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertCount(1, $findings);
        $this->assertSame('payment_page', $findings[0]->checkKey);
        $this->assertSame('error', $findings[0]->severity->value);
    }

    public function test_applies_to_is_false_when_checkout_disabled(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '']);

        $this->assertFalse($this->check()->appliesTo(new StoreTarget($store->id, $store->primary_url)));
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageCheckTest.php`
Expected: FAIL — class not found.

- [x] **Step 3: Write PaymentPageCheck and register it**

Create `app/Scanner/Checks/PaymentPageCheck.php`:
```php
<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class PaymentPageCheck implements Check
{
    public function __construct(
        private CheckoutPageResolver $resolver,
        private Prober $prober,
        private PaymentPageParser $parser,
    ) {}

    public function key(): string
    {
        return 'payment_page';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return $this->resolver->resolve($target) !== null;
    }

    public function run(StoreTarget $target): array
    {
        $url = $this->resolver->resolve($target);
        if ($url === null) {
            return [];
        }

        $response = $this->prober->fetch($url);
        if (! $response->successful()) {
            return [new FindingData(
                $this->key(),
                Severity::Error,
                "Checkout page unreachable at {$url}",
                ['url' => $url, 'status' => $response->status()],
                'checkout_unreachable',
            )];
        }

        $checkoutHost = (string) parse_url($url, PHP_URL_HOST);
        $firstParty = (array) config('scanner.first_party_hosts', []);
        $findings = [];

        foreach ($this->parser->parse($response->body()) as $script) {
            $host = parse_url($script->src, PHP_URL_HOST) ?: null;
            if ($host === null || $host === $checkoutHost || in_array($host, $firstParty, true)) {
                continue; // first-party
            }

            $findings[] = new FindingData(
                'payment_script_inventory',
                Severity::Info,
                "Third-party script on checkout: {$script->src}",
                ['src' => $script->src, 'integrity' => $script->integrity],
                $script->src,
            );

            if ($script->integrity === null) {
                $findings[] = new FindingData(
                    'payment_script_sri',
                    Severity::Medium,
                    "Payment-page script lacks Subresource Integrity: {$script->src}",
                    ['src' => $script->src],
                    $script->src,
                );
            }
        }

        if ($this->cspIsWeak($response->header('Content-Security-Policy'))) {
            $findings[] = new FindingData(
                'payment_page_csp',
                Severity::High,
                'Checkout page has a missing or permissive Content-Security-Policy',
                ['csp' => $response->header('Content-Security-Policy')],
                'payment_page_csp',
            );
        }

        return $findings;
    }

    private function cspIsWeak(string $csp): bool
    {
        if (trim($csp) === '') {
            return true;
        }

        $lower = strtolower($csp);
        $directive = $this->directive($lower, 'script-src') ?? $this->directive($lower, 'default-src');

        if ($directive === null) {
            return true;
        }

        if (str_contains($directive, "'unsafe-inline'")) {
            return true;
        }

        return preg_match('/(^|\s)\*(\s|$)/', $directive) === 1;
    }

    private function directive(string $csp, string $name): ?string
    {
        foreach (explode(';', $csp) as $part) {
            $part = trim($part);
            if ($part === $name) {
                return '';
            }
            if (str_starts_with($part, $name.' ')) {
                return trim(substr($part, strlen($name)));
            }
        }

        return null;
    }
}
```

Edit `app/Scanner/ScannerServiceProvider.php` — add the import `use App\Scanner\Checks\PaymentPageCheck;` and append `PaymentPageCheck::class` to the `CHECKS` constant array (after `NpmAuditCheck::class`). Leave every other binding and check entry unchanged.

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageCheckTest.php`
Expected: PASS (6 tests).

- [x] **Step 5: Run the full suite (wiring resolves cleanly)**

Run: `./vendor/bin/phpunit`
Expected: PASS — all prior tests + the new ones; the tagged `scanner.checks` set resolves `PaymentPageCheck` (autowired resolver/prober/parser).

- [x] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add PaymentPageCheck (inventory + SRI + CSP) and register it"
```

---

### Task 5: external_script_drift (cross-scan)

**Files:**
- Modify: `app/Scanner/Checks/PaymentPageCheck.php`
- Test: `tests/Feature/Scanner/Checks/PaymentPageDriftTest.php`

**Interfaces:**
- Consumes: `App\Models\Scan`, this store's previous completed scan's `payment_script_inventory` findings.
- Produces: `PaymentPageCheck::run()` additionally emits **`external_script_drift`** (High, identity=src) for each current third-party script that is absent from the store's previous completed scan's inventory (`change=added`) or present with a changed integrity (`change=integrity_changed`). Only when a previous completed scan exists (first-ever scan → no drift).

- [x] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/PaymentPageDriftTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentPageDriftTest extends TestCase
{
    use RefreshDatabase;

    private function check(): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
    }

    private function fakeCheckout(string $html): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response($html, 200, ['Content-Security-Policy' => "script-src 'self'"])]);
    }

    private function seedPreviousInventory(Store $store, array $srcs): void
    {
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()]);
        foreach ($srcs as $src => $integrity) {
            $scan->findings()->create([
                'store_id' => $store->id,
                'check_key' => 'payment_script_inventory',
                'severity' => 'info',
                'title' => "Third-party script on checkout: {$src}",
                'detail' => ['src' => $src, 'integrity' => $integrity],
                'fingerprint' => sha1("payment_script_inventory|x|{$src}"),
                'first_seen_at' => now(),
            ]);
        }
    }

    private function driftKeys(array $findings): array
    {
        return array_values(array_map(
            fn ($f) => $f->detail['src'],
            array_filter($findings, fn ($f) => $f->checkKey === 'external_script_drift'),
        ));
    }

    public function test_new_third_party_script_is_flagged_as_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/old.js' => 'sha384-old']);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/old.js" integrity="sha384-old"></script><script src="https://evil.cdn.com/skim.js"></script>');

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertSame(['https://evil.cdn.com/skim.js'], $this->driftKeys($findings));
    }

    public function test_unchanged_set_has_no_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/old.js' => null]);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/old.js"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_no_previous_scan_means_no_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->fakeCheckout('<script src="https://evil.cdn.com/skim.js"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_changed_integrity_is_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/a.js' => 'sha384-old']);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/a.js" integrity="sha384-NEW"></script>');

        $this->assertSame(['https://cdn.thirdparty.com/a.js'], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageDriftTest.php`
Expected: FAIL — no `external_script_drift` findings emitted yet.

- [x] **Step 3: Add the drift block to PaymentPageCheck**

Edit `app/Scanner/Checks/PaymentPageCheck.php` — add `use App\Models\Scan;` to the imports. Inside `run()`, accumulate the current third-party scripts in the existing loop and add a drift comparison after it. Specifically:

Add a `$current = [];` declaration next to `$findings = [];`, and inside the third-party branch of the loop (right after the inventory `FindingData` is appended) record:
```php
            $current[$script->src] = $script->integrity;
```

Then, immediately BEFORE the CSP block (`if ($this->cspIsWeak(...))`), insert the drift comparison:
```php
        $previous = Scan::query()
            ->where('store_id', $target->storeId)
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->orderByDesc('id')
            ->first();

        if ($previous !== null) {
            $previousSrcs = $previous->findings()
                ->where('check_key', 'payment_script_inventory')
                ->get()
                ->mapWithKeys(fn ($f) => [$f->detail['src'] => $f->detail['integrity'] ?? null])
                ->all();

            foreach ($current as $src => $integrity) {
                $isNew = ! array_key_exists($src, $previousSrcs);
                $changed = ! $isNew && ($previousSrcs[$src] ?? null) !== $integrity;

                if ($isNew || $changed) {
                    $findings[] = new FindingData(
                        'external_script_drift',
                        Severity::High,
                        $isNew
                            ? "New third-party script appeared on checkout since last scan: {$src}"
                            : "Third-party checkout script changed (integrity differs) since last scan: {$src}",
                        ['src' => $src, 'integrity' => $integrity, 'change' => $isNew ? 'added' : 'integrity_changed'],
                        $src,
                    );
                }
            }
        }
```

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageDriftTest.php`
Expected: PASS (4 tests).

- [x] **Step 5: Run the Task-4 test to confirm no regression**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageCheckTest.php`
Expected: PASS — the single-page tests still hold (they have no previous scan, so no drift is added).

- [x] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add external_script_drift (cross-scan inventory diff) to PaymentPageCheck"
```

---

### Task 6: Remediation entries + full suite + end-to-end

**Files:**
- Modify: `app/Scanner/Reporting/Remediation.php`
- Test: `tests/Feature/Scanner/Checks/PaymentPageEndToEndTest.php`

**Interfaces:**
- Produces: `Remediation::MAP` gains `payment_script_inventory`, `payment_script_sri`, `payment_page_csp`, `external_script_drift` entries.
- Produces: an end-to-end test proving `PaymentPageCheck` findings persist through `ScanRunner` with the right `check_key`s and severities.

- [x] **Step 1: Write the failing test**

Create `tests/Feature/Scanner/Checks/PaymentPageEndToEndTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\Reporting\Remediation;
use App\Scanner\ScanRunner;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentPageEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_remediation_covers_the_new_keys(): void
    {
        foreach (['payment_script_inventory', 'payment_script_sri', 'payment_page_csp', 'external_script_drift'] as $key) {
            $this->assertNotSame(
                Remediation::for('__unmapped__'),
                Remediation::for($key),
                "expected specific remediation for {$key}",
            );
        }
    }

    public function test_payment_findings_persist_through_scanrunner(): void
    {
        Http::fake([
            'https://shop.test/checkout' => Http::response(
                '<script src="https://cdn.thirdparty.com/pay.js"></script>',
                200,
                ['Content-Security-Policy' => "script-src 'unsafe-inline'"],
            ),
        ]);

        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $check = new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
        (new ScanRunner([$check]))->run(new StoreTarget($store->id, $store->primary_url), $scan);

        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_script_inventory']);
        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_script_sri', 'severity' => 'medium']);
        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_page_csp', 'severity' => 'high']);
    }
}
```

- [x] **Step 2: Run test to verify it fails**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageEndToEndTest.php`
Expected: FAIL — `Remediation::for()` returns the generic fallback for the new keys.

- [x] **Step 3: Add the Remediation entries**

Edit `app/Scanner/Reporting/Remediation.php` — add these four entries to the `MAP` const (after `'scan'`):
```php
        'payment_script_inventory' => 'Review each third-party script loaded on the payment page and confirm it is authorized and necessary (PCI DSS 6.4.3).',
        'payment_script_sri' => 'Add a Subresource Integrity (integrity=) attribute to the payment-page script, or self-host it.',
        'payment_page_csp' => 'Set a strict Content-Security-Policy on the checkout page: an explicit script-src allowlist with no unsafe-inline or wildcard.',
        'external_script_drift' => 'Investigate the new or changed third-party script on the checkout page and confirm the change was authorized (PCI DSS 11.6.1).',
```

- [x] **Step 4: Run test to verify it passes**

Run: `./vendor/bin/phpunit tests/Feature/Scanner/Checks/PaymentPageEndToEndTest.php`
Expected: PASS (2 tests).

- [x] **Step 5: Run the full suite**

Run: `./vendor/bin/phpunit`
Expected: PASS — all prior tests (Plans 1–5, 108) plus every Phase 5 test added in Tasks 1–6.

- [x] **Step 6: Commit**

```bash
./vendor/bin/pint app/Scanner tests
git add -A
git commit -m "feat: add PCI payment-page remediation copy + end-to-end coverage"
```

---

## Self-Review

**Spec coverage (against `2026-07-13-scanner-pci-payment-page-design.md`):**
- §3.1 config + `checkout_path` migration → Task 1. ✔
- §3.2 `CheckoutPageResolver` (default/override/`''`-disable) → Task 2. ✔
- §3.3/§3.4 `PaymentPageParser` + `ScriptTag` (DOMDocument, inline-skip, malformed-safe) → Task 3. ✔
- §3.5 `PaymentPageCheck`: inventory (Info) / SRI (Medium) / CSP (High) / drift (High) / unreachable Error / third-party classification / `appliesTo` skip → Tasks 4 (single-page) + 5 (drift). ✔
- §3.6 `Remediation` entries + `CHECKS` registration → Tasks 4 (register) + 6 (remediation). ✔
- §5 error handling: unreachable → Error finding, malformed HTML safe, passive GET-only → Tasks 3, 4. ✔
- §2 decisions: configurable path (Task 1/2), inventory-drift-no-table (Task 5), host+allowlist classification (Task 4), single consolidated check (Task 4). ✔

**Placeholder scan:** No TBD/TODO; every code and test step is complete and runnable. ✔

**Type consistency:** `CheckoutPageResolver::resolve(StoreTarget): ?string` used by the check's `appliesTo`+`run` (Tasks 2, 4). `PaymentPageParser::parse(string): ScriptTag[]` and `ScriptTag{src,integrity}` consumed in Task 4's loop. `FindingData(checkKey, severity, title, detail, identity)` — five-arg form used throughout (no advisoryId needed here). Drift reads `detail['src']`/`detail['integrity']` written by the inventory findings (same shape, Tasks 4 & 5). `Remediation::for(string): string` keys match the emitted `check_key`s (Tasks 4, 5, 6). ✔

**Deferred (intentional):** body-hash tamper baseline; inline-script heuristics; eTLD+1 classification; checkout auto-discovery; GitHub/NVD advisory sources + accumulated Low-severity ledger items (unrelated).

---

## Execution Notes (2026-07-14)

All 6 tasks implemented and committed on `feat/scanner-pci-payment-page`. Full suite: **134 passing** (128 baseline + 6 net new). Pint clean. Two planned tests asserted behavior that could not hold; both were corrected in the **test**, not the implementation.

**1. Task 3 — malformed-HTML fixture (`PaymentPageParserTest`).**
The planned fixture left the first `<script>` unclosed:
```html
<script src="/x.js"><body><script src="//cdn.x.com/y.js" integrity="sha384-y">
```
An unclosed `<script>` swallows the rest of the document as its own raw text — spec-compliant behavior that browsers share — so the nested tag is never a real element and `//cdn.x.com/y.js` can never be extracted. Verified directly against `DOMDocument`. Closing the first tag keeps the HTML malformed (no `<html>`/`<head>`, stray `<body>`, unterminated trailing tag) and both original assertions pass unchanged. The parser was left alone deliberately: reporting a script a browser would never execute is a false positive, which is the costliest kind of error on a checkout page. The swallowing behavior is now pinned by `test_script_nested_in_unclosed_script_is_not_reported`.

**2. Task 4 — CSP test re-faked the same URL mid-test (`PaymentPageCheckTest`).**
`test_weak_csp_is_flagged_strict_csp_is_not` called `Http::fake()` twice for `https://shop.test/checkout`, expecting the second to override. Laravel **merges** stubs and the first match wins, so the "strict CSP" leg was still served the weak `'unsafe-inline'` response and the assertion failed. Verified against the HTTP client directly. Note this test would have passed for the wrong reason had `cspIsWeak()` been broken. Split into one test per CSP shape so each gets its own fake, and added the wildcard (`script-src *`) and `default-src`-fallback branches — both implemented by the plan but never exercised.

**Verification status:** the DOM and HTTP-fake behaviors above were each confirmed by direct execution before any code was changed; no fix was applied on suspicion alone.
