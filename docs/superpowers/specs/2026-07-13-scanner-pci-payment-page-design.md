# Scanner PCI Payment-Page Checks (Phase 5) — Design

**Date:** 2026-07-13
**Status:** Approved (design phase complete)
**Owner:** Ryan
**Parent design:** `2026-07-11-ecommerce-security-scanner-design.md` §6 Tier 3 (this refines that phase)

## 1. Purpose & Scope

Add the Tier-3 anti-Magecart / PCI DSS 4.0.1 §6.4.3 & §11.6.1 checks that inspect each
store's **checkout / payment page** for third-party script risk — the highest-value
e-commerce-specific coverage. This is the final build phase of the scanner.

**In scope**
- `payment_script_inventory` — enumerate third-party scripts on the checkout page (PCI 6.4.3).
- `payment_script_sri` — third-party payment-page scripts lacking Subresource Integrity.
- `payment_page_csp` — checkout page missing a CSP, or one permissive enough to allow script injection.
- `external_script_drift` — a third-party script that appeared (or changed integrity) since the
  store's previous scan (PCI 11.6.1 tamper-detection signal).
- A configurable checkout-path seam so the checks know which URL to inspect.
- Remediation copy for the four new finding types (Phase 7 email).

**Out of scope (deferred, §7)**
- Body-hash tamper baseline (fetch + hash each script body) — inventory-drift only for v1.
- Inline-script skimmer heuristics; registrable-domain (eTLD+1) classification.
- Auto-discovery of the checkout URL.

## 2. Key Decisions (from brainstorming)

| Question | Decision |
|---|---|
| Locate the checkout page | **Configurable path.** A nullable `store_scan_settings.checkout_path`; effective path = that value if set, else `config('scanner.checkout_path')` (default `/checkout`). A store with `checkout_path = ''` has no checkout → PCI checks skip cleanly. |
| Drift depth | **Inventory drift vs previous scan.** Track the set of third-party `<script>` (src + declared `integrity`) and compare to the store's previous completed scan's `payment_script_inventory` findings — reusing scan history like Phase 7's diff. No new table, no script-body fetches. |
| Third-party classification | **Host-based + config allowlist.** A `<script src>` is third-party if its host ≠ the checkout page's host AND its host is not in `config('scanner.first_party_hosts')` (default `[]`, e.g. the operator's own `cdn.mystore.com`). |
| Check structure | **One consolidated `PaymentPageCheck`** (not four classes) — fetches + parses the checkout page once and emits findings tagged with the four catalog `check_key`s. DRY, single fetch; reports still distinguish the four concerns. |

## 3. Architecture

Reuses existing seams: `App\Scanner\Contracts\Check`, `Prober`, `ScanRunner`, `FindingData`,
`Severity`, `StoreTarget`, `App\Models\{Scan,Finding,StoreScanSetting}`. New code under
`App\Scanner\Checks\` and `App\Scanner\Checks\Payment\`.

New components:

1. **Config + schema** — `store_scan_settings.checkout_path` (nullable string); config
   `scanner.checkout_path` (default `/checkout`) and `scanner.first_party_hosts` (default `[]`).

2. **`App\Scanner\Checks\Payment\CheckoutPageResolver`** — `resolve(StoreTarget $target): ?string`.
   Loads the store's `StoreScanSetting`; effective path = `setting->checkout_path` when the column
   is non-null, else `config('scanner.checkout_path', '/checkout')`. Returns `null` when the
   effective path is an empty string (checkout disabled). Otherwise returns
   `rtrim($target->url, '/').'/'.ltrim($path, '/')`.

3. **`App\Scanner\Checks\Payment\PaymentPageParser`** — pure. `parse(string $html): array` of
   `ScriptTag` (`{ ?string $src, ?string $integrity }`) for every `<script>` element with a
   non-empty `src`, using PHP's built-in `DOMDocument` (libxml errors suppressed → malformed HTML
   yields the scripts it can find, never throws). Inline scripts (no `src`) are ignored.

4. **`App\Scanner\Checks\Payment\ScriptTag`** — readonly `{ string $src, ?string $integrity }`.

5. **`App\Scanner\Checks\PaymentPageCheck implements Check`** — `key()='payment_page'`.
   - `__construct(CheckoutPageResolver $resolver, Prober $prober, PaymentPageParser $parser)`.
   - `appliesTo(target)` = `$resolver->resolve($target) !== null`.
   - `run(target)`:
     - `$url = resolve(target)`; `GET` it via `Prober`. Non-success (4xx/5xx/unreachable) → a single
       **Error** finding (`check_key='payment_page'`, "Checkout page unreachable at {url}") and return.
     - Parse scripts; `$checkoutHost` = host of `$url`; `$firstParty` = `config('scanner.first_party_hosts',[])`.
       A script is third-party if its resolved host ≠ `$checkoutHost` and ∉ `$firstParty`. Relative
       `src` (no host) = same host = first-party.
     - **inventory** (Info, one per third-party script, identity=src): `detail = {src, integrity}`.
       These findings are the drift baseline.
     - **payment_script_sri** (Medium, per third-party script with empty/missing `integrity`).
     - **payment_page_csp** (High): checkout response has no `Content-Security-Policy`, OR its
       effective script directive (`script-src`, or `default-src` when `script-src` absent) is
       missing/contains `'unsafe-inline'`/contains a bare `*`.
     - **external_script_drift** (High): only when a previous completed scan exists — a current
       third-party `src` absent from the previous scan's `payment_script_inventory` finding srcs
       (newly appeared), or present-but-integrity-changed.

6. **`Remediation`** (Phase 7) — add entries for `payment_script_inventory`, `payment_script_sri`,
   `payment_page_csp`, `external_script_drift`. Register `PaymentPageCheck` in
   `ScannerServiceProvider::CHECKS`.

## 4. Data Flow

```
ScanRunner::run
  └── PaymentPageCheck (tagged scanner.checks)
        ├── CheckoutPageResolver::resolve(target)     → null? appliesTo=false (skip)
        ├── Prober::fetch(checkoutUrl)                 → one rate-limited GET
        │     └── non-success → Error finding "Checkout page unreachable", return
        ├── PaymentPageParser::parse(html)            → ScriptTag[]
        ├── classify third-party (host ≠ checkout host, ∉ first_party_hosts)
        ├── emit: inventory (Info) · SRI (Medium) · CSP (High)
        └── drift (High): current third-party srcs vs the store's previous completed scan's
                          payment_script_inventory finding srcs   (no new table)
```

## 5. Error Handling

- **Never a silent gap:** an unreachable or misconfigured checkout URL emits a surfaced Error
  finding, not a silent skip. A store with `checkout_path=''` is a deliberate skip (`appliesTo`
  false), which the Phase-7 coverage footer already frames as "not assessed".
- **Malformed HTML never crashes:** `DOMDocument` parses with libxml internal-error handling; a
  garbled page yields whatever scripts are parseable (possibly none), never an exception.
- **Passive & read-only:** a single `GET` of the checkout page; no script bodies fetched, no
  active payloads. Untrusted HTML/attributes are treated as data (never executed/rendered raw).
- **Per-check isolation** is unchanged — a `PaymentPageCheck` exception is caught by `ScanRunner`
  and recorded as an error finding without affecting other checks or stores.

## 6. Testing Strategy

`Http::fake()` fixtures — deterministic, no network:
- **`PaymentPageParser`:** extracts `src`/`integrity` from well-formed and malformed HTML; ignores
  inline scripts; returns `[]` on empty/garbage input.
- **`CheckoutPageResolver`:** builds `primary_url + path`; uses the config default when the setting
  is null; returns null when `checkout_path=''`; honors a per-store custom path.
- **`PaymentPageCheck` (single-page):** fixture checkout HTML → correct inventory (third-party only,
  first-party/allowlisted excluded), SRI findings for scripts missing integrity, CSP finding for
  missing/`unsafe-inline`/`*` and none for a strict CSP; unreachable checkout → Error finding;
  `checkout_path=''` → `appliesTo` false.
- **`external_script_drift`:** seed a previous completed scan with inventory findings; a new
  third-party script in the current parse → drift finding; an unchanged set → no drift; first-ever
  scan (no previous) → no drift.
- **End-to-end:** a store + fixture checkout page run through `ScanRunner` asserts the expected
  `payment_*` findings persist with the right `check_key`s and severities.

## 7. Deferred (documented, not built this phase)

- Body-hash tamper baseline (fetch + hash each third-party script body; a `script_baselines` table).
- Inline-script skimmer heuristics.
- Registrable-domain (eTLD+1) third-party classification (public-suffix-list dependency).
- Automatic checkout-URL discovery.
- GitHub Advisory + NVD advisory sources (Plan 2b) and the accumulated Low-severity ledger items —
  unrelated to this phase.

## 8. References

- Parent design §6 Tier 3 (payment-page checks), §10 (Error Handling).
- PCI DSS 4.0.1 §6.4.3 (payment-page script inventory + authorization + integrity) & §11.6.1
  (change/tamper detection). OWASP anti-Magecart / client-side security guidance.
