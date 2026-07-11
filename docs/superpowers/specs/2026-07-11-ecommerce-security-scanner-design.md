# eCommerce Store Security Scanner — Design

**Date:** 2026-07-11
**Status:** Approved (design phase complete)
**Owner:** Ryan

## 1. Purpose & Scope

A WPScan-style vulnerability scanner built **natively into a Laravel control-plane** to scan
the eCommerce SaaS platform's own tenant stores for security issues. It is authorized,
defensive security tooling operating only against assets the operator owns/hosts.

The scanner runs **on-demand** from the control-plane and **on a per-store schedule**, and
emails **professional reports** to store owners after every scan.

**Explicitly in scope**
- Safe/passive external (black-box) checks against live stores.
- Inside-out SBOM/dependency checks using each store's lockfiles.
- Public, API-based vulnerability data: OSV.dev, GitHub Advisory DB, NVD.
- Per-store configuration (enable/disable, frequency, recipients).
- Scheduled + on-demand scanning; always-send email reports.
- Scale target: **≥ 10,000 stores**.

**Explicitly out of scope (v1)**
- Active/aggressive testing (fuzzing, injection payloads, auth brute force).
- Authenticated crawling / access-control testing.
- A separate microservice — the scanner lives inside the Laravel app.

## 2. Key Decisions (from brainstorming)

| Question | Decision |
|---|---|
| Store platform | Operator's own custom Laravel/PHP platform (+ JS front-ends) |
| Scan vantage | **Both** — passive black-box **and** SBOM/inside-out |
| Scanner stack | **Laravel-native module** in the existing control-plane |
| Vuln sources | **OSV.dev + GitHub Advisory DB + NVD** |
| Probe intensity | **Safe/passive only** (zero risk to live stores) |
| Schedule config | **Per-store settings** in control-plane + on-demand |
| Report delivery | **Always send** after each scan (owner summary + admin detail) |
| Codebase | **Greenfield standalone** Laravel module, clean seams for integration |

## 3. Architecture

Native Laravel domain module. Reuses Laravel's scheduler, queues, and Mailables.
Two clean interfaces keep every unit independently understandable and testable:

- **`Check`** — `run(StoreTarget): Finding[]`. Add/remove checks without touching the runner.
- **`AdvisorySource`** — `lookup(Package): Advisory[]`. Data sources are interchangeable/mockable.

The `ScanRunner` only orchestrates checks; it never makes HTTP or CVE-API calls directly.
Only passive checks are registered, making the system safe-by-construction.

```
Scheduler
├── DispatchDueScansJob ── batches + jitters due stores → per-store ScanRunner jobs
└── AdvisorySyncJob ────── refreshes advisory_cache from OSV/GitHub/NVD (own cadence,
                           rate-limited, runs regardless of scan volume)
Redis + Horizon (queues, concurrency, autoscale)
│
└── ScanRunner (per store, isolated, retried)
      ├── Checks ── passive HTTP (rate-limited outbound) + SBOM (reads advisory_cache)
      ├── persists Findings (indexed, retained N cycles)
      └── ScanCompleted event → SendScanReport listener → ReportMailable (throttled)

Horizontal scale = add stateless worker nodes.
```

## 4. Scalability to ≥ 10,000 Stores

A single scan is network-I/O-bound (~20–40 HTTP requests, ~5–10s) and embarrassingly
parallel. ~10k weekly scans ≈ 15–30 worker-hours serial; ~1 hour with 20 workers.

Four commitments make 10k hold:

1. **Advisory data is synced, not fetched live.** `AdvisorySyncJob` populates a **shared
   `advisory_cache`** (keyed by package+version, not by store) on its own cadence. Scans read
   only the cache. This decouples scan throughput from API rate limits (NVD ≈ 50 req/30s).
2. **Redis + Laravel Horizon** for queues — worker concurrency, autoscale by depth, stateless
   workers scale horizontally.
3. **Batched + jittered dispatch** with a Redis-backed outbound rate limiter (per-host and
   global) so scans never self-DDoS infra or trip a WAF. No thundering herd.
4. **Retention + indexing** on `findings`/`scans`; report emails via a transactional provider
   (SES/Postmark), queued and throttled.

Known limit: heavy *active* scanning would be 100–1000× the I/O and need a dedicated fleet.
The safe/passive decision is what keeps 10k affordable.

## 5. Data Model

```
stores                    (existing control-plane table)
  id, name, primary_url, owner_email/owner_id

store_scan_settings       (1:1 with stores)
  store_id, enabled, frequency(daily|weekly|monthly),
  next_due_at, recipients(json), manifest_source(control_plane|none)

scans
  id, store_id, trigger(scheduled|on_demand),
  status(queued|running|completed|completed_with_errors|failed),
  started_at, finished_at, summary_counts(json), error(nullable)

findings
  id, scan_id(idx), store_id(idx), check_key, severity(critical|high|medium|low|info),
  title, detail(json evidence), advisory_id(nullable FK), fingerprint, first_seen_at, resolved_at

advisory_cache            (SHARED across all stores — scaling keystone)
  id, source(osv|github|nvd), external_id, ecosystem(composer|npm),
  package, affected_ranges(json), fixed_versions(json), severity, cvss,
  summary, references(json), synced_at
  UNIQUE(source, external_id, package)
```

Notes:
- `advisory_cache` keyed by package (not store) → 10k stores share one dataset; version
  matching happens at scan time in PHP.
- `findings.fingerprint = hash(check_key + target + identity)` tracks an issue across scans
  → reports show new/still-open/resolved. Enables retention (prune old `scans`, keep timeline).
- Retention: keep finding fingerprint timelines + `summary_counts` trend; prune raw `scans`
  older than a configurable window (default 90 days).

## 6. Check Catalog

Grounded in OWASP Top 10:2025, OWASP Secure Headers Project, and PCI DSS 4.0.1
§6.4.3/§11.6.1 (payment-page / e-skimming controls, mandatory since 2025-03-31).

### Tier 1 — Passive black-box (in scope)
- **Transport/TLS:** `tls_config` (expiry, weak protocols/ciphers, hostname, chain), `hsts`,
  `mixed_content`, `https_redirect`
- **Security headers:** `csp` (present + not loose), `x_frame_options`/`frame_ancestors`,
  `x_content_type_options`, `referrer_policy`, `permissions_policy`, `cross_origin_policies`
  (COOP/COEP/CORP), `cors_misconfig`, `header_info_leak` (Server/X-Powered-By → advisory_cache)
- **Cookies/session:** `cookie_flags` (Secure/HttpOnly/SameSite)
- **Exposed surface / info disclosure:** `exposed_paths` (.env, .git, .svn, backups/.sql,
  composer.lock/package.json, phpinfo, storage/logs, .DS_Store), `debug_mode`,
  `directory_listing`, `dangerous_methods` (TRACE/PUT), `admin_exposure` (report only),
  `default_files`
- **Email/spoofing hygiene:** `email_auth` (SPF, DKIM presence, DMARC)
- **DNS/domain hygiene:** `dns_hygiene` (dangling CNAME → subdomain takeover, missing CAA)

### Tier 2 — SBOM / supply chain (in scope) — OWASP A03:2025
- `composer_audit`, `npm_audit` (lockfile → advisory_cache → VersionMatcher)
- `outdated_runtime` (disclosed PHP/nginx/framework versions → known CVEs)

### Tier 3 — eCommerce / PCI payment-page (in scope, high value)
- `payment_script_inventory` (enumerate 3rd-party scripts on checkout — PCI 6.4.3)
- `payment_script_sri` (payment-page scripts lacking Subresource Integrity — PCI 6.4.3)
- `payment_page_csp` (stricter CSP on checkout — anti-Magecart)
- `external_script_drift` (hash 3rd-party checkout scripts per scan; alert on change —
  supports PCI 11.6.1 tamper-detection)

### Tier 4 — Out of reach for passive scanning (documented gap, NOT silently omitted)
Every report includes a coverage-gap footer marking these "not assessed — requires
authenticated/active testing": A01 Broken Access Control, A05 Injection, A04/A06
Insecure/Design & business logic, A08/A09 Logging/Alerting, A10 Exceptional-condition handling.

## 7. Manifest Acquisition (SBOM)

`ManifestProvider` interface — `manifestFor(Store): ?Manifest`.
- **Primary:** control-plane provides each store's `composer.lock` / `package-lock.json` from
  its build artifact/repo (`manifest_source = control_plane`).
- **Fallback:** returns null → SBOM checks' `appliesTo()` skips cleanly; passive checks still
  run. Never crashes, never reports a false "clean."

No git/registry scraper or in-store agent in v1 (YAGNI).

## 8. Vuln Matching

- Sources normalized to a common `Advisory` shape; cached in `advisory_cache`.
- **`VersionMatcher` per ecosystem** (Composer constraints, npm semver, OSV range events) —
  heaviest test coverage in the project. A wrong range = missed CVE or false alarm.

## 9. Scheduling, Dispatch & Reporting

- **Scheduler** (1-min cron, single scheduler node) runs `DispatchDueScansJob`:
  select `enabled AND next_due_at <= now()`, dispatch as a Laravel Batch with per-job jitter,
  bump `next_due_at` by frequency.
- **`AdvisorySyncJob`** on its own cadence/queue; rate-limited per source.
- **On-demand** = same `ScanRunner` dispatched from a control-plane button/API
  (`trigger=on_demand`) — identical code path, no drift.
- **Reporting:** `ScanCompleted` event → queued `SendScanReport` listener → builds ReportData
  (summary_counts + fingerprint diff) → renders Markdown Mailable → sends to
  `owner_email + recipients` via transactional provider, throttled on a `mail` queue.
- **Always-send:** clean scans → branded "All clear ✓" email; findings → prioritized report
  (Critical→Info) with plain-English impact + remediation + Tier 4 gap footer.
- **Two audiences:** owner-friendly Mailable; admin sees full technical `detail` + evidence
  in control-plane UI.
- **Idempotency:** report keyed to `scan_id`; retried listener won't double-send.

## 10. Error Handling

Fail loud, never silently pass:
- A check that errors emits an `error` finding ("check X could not complete"); scan marked
  `completed_with_errors`; report footer lists what didn't run. **Never a false "clean."**
- Bounded timeouts, capped retries, per-host circuit breaking.
- Advisory sync failures degrade gracefully to last-good cache; report notes staleness if
  `synced_at` is old.
- All external input (HTTP responses, lockfiles, advisory payloads) treated as untrusted.
- Per-store `ScanRunner` isolation: one store's failure never blocks the batch; unreachable
  target → "scan failed — target unreachable" finding, not a silent gap.

## 11. Testing Strategy

- **Each `Check`** unit-tested against recorded HTTP fixtures — no live network, deterministic.
- **`VersionMatcher`** table-driven tests per ecosystem incl. edges (pre-releases, gapped
  ranges, wildcards).
- **`AdvisorySource`** clients tested against captured OSV/GitHub/NVD fixtures incl.
  normalization.
- **`ScanRunner`** integration test with fake checks → orchestration, persistence, event
  dispatch, failure isolation.
- **Report Mailable** snapshot-tested (clean / findings / errors).
- **End-to-end** against a deliberately-vulnerable fixture target (missing headers, exposed
  `.env`, known-vulnerable pinned dependency) → asserts expected findings.

## 12. Build Phases (each independently shippable)

1. **Foundations** — migrations (5 tables), models, `store_scan_settings`, config.
2. **Advisory pipeline** — `AdvisorySource` clients + normalizer + `AdvisorySyncJob` +
   `VersionMatcher`. *(Highest correctness risk; first.)*
3. **Check engine** — `Check` interface, `ScanRunner`, Tier 1 passive checks.
4. **SBOM checks** — `ManifestProvider` seam + `composer_audit`/`npm_audit`.
5. **eCommerce/PCI checks** — Tier 3 payment-page inventory/SRI/CSP/drift.
6. **Scheduling & dispatch** — scheduler, `DispatchDueScansJob`, batching/jitter, Horizon,
   on-demand trigger.
7. **Reporting** — `ScanCompleted` event, Markdown Mailable, always-send delivery, admin view.

After phase 3 the system already scans passively and shows findings; supply-chain, PCI,
scheduling, and email layer on top.

## References

- OWASP Top 10:2025 — https://owasp.org/Top10/2025/
- OWASP Secure Headers Project — https://owasp.org/www-project-secure-headers/
- OWASP HTTP Headers Cheat Sheet — https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html
- PCI SSC — Payment Page Security & Preventing E-Skimming — https://blog.pcisecuritystandards.org/new-information-supplement-payment-page-security-and-preventing-e-skimming
- PCI DSS 4.0.1 §6.4.3 & §11.6.1 — https://jscrambler.com/blog/pci-dss-4-0-1
- OSV.dev API — https://osv.dev/
- GitHub Advisory Database — https://github.com/advisories
- NVD API — https://nvd.nist.gov/developers
