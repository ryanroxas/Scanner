# Subagent-Driven Execution — Progress Ledger

Plan: docs/superpowers/plans/2026-07-11-scanner-mvp-foundations-and-checks.md
Branch policy: implementation must run on a feature branch, NOT main.

## Status: PAUSED (pre-Task 1) — awaiting PHP/Composer toolchain
- No tasks started. No implementation commits exist yet.
- Blocker: host has no PHP or Composer; apt install needs sudo (unavailable
  non-interactively). Docker IS available (php:8.3-cli pulls fine) as a fallback.
- User chose to provision the environment themselves, then resume.

## To resume
1. Ensure `php` (8.4.x) and `composer` (2.x) are on PATH (verify: `php -v && composer -V`).
2. Create a feature branch off main (e.g. `git switch -c feat/scanner-mvp`).
3. Re-invoke superpowers:subagent-driven-development against the plan above.
4. Start at Task 1; append `Task N: complete (...)` lines here as each review passes.

## Tasks (none complete)
- [x] Task 1: Scaffold Laravel app + Severity enum + config
- [x] Task 2: Migrations & models (5 tables)
- [x] Task 3: StoreTarget / FindingData / Check interface
- [x] Task 4: ScanRunner (orchestration + failure isolation)
- [x] Task 5: Prober + SecurityHeadersCheck
- [x] Task 6: CookieFlagsCheck [+false-negative fix]
- [x] Task 7: ExposedPathsCheck
- [x] Task 8: TlsConfigCheck + CertificateFetcher
- [x] Task 9: Wire tagged checks + ScanStore action [+hermetic test fix]
- [x] Task 10: scanner:scan command + full-suite green

Task 1: complete (commit 4828d15, review clean)
Task 2: complete (commit a0640af, review clean; minor: brief-inherited redundant findings.store_id/scan_id index  14 defer to final review)
Task 3: complete (commit 14fbbba, review clean)
Task 4: complete (commit 9aa8ea0, review clean)
Task 4: complete (commits 9aa8ea0 + fix bc2f80d, re-review clean; minor for final review: hoist $check->key() to a local in the catch block (app/Scanner/ScanRunner.php))
Task 5: complete (commit 7480b81, review clean; note: PHPUnit 12 final TestCase::run() forces test helper rename run()->runCheck()  14 applies to Tasks 6,7 too)
Task 6: complete (commit 497e35a + fix 69ba6f3, re-review clean; fixed Set-Cookie substring false-negative via attribute parsing)
Task 7: complete (commit b5eb604, review clean; minor for final review: broaden soft-404 heuristic  14 currently over-reports, safe direction)
Task 8: complete (commit 6e1ab18 + fix 7afddca, review clean; added openssl_x509_parse false guard)
NOTE for final: test files under tests/Unit/Scanner/Checks trip pint --test (anonymous-class style)  14 run a pint pass on tests/ before ship.
Task 9: complete (commit 96884b2 + fix 1ed4776, review clean; made feature test hermetic  14 fake CertificateFetcher, strict completed)
Task 10: complete (commit 5ba1ee9, review clean; full suite 26/26)

## FINAL REVIEW: PASSED (opus, whole-branch) — Ready to merge
- No Critical/blocking issues. Fail-loud + passive-only invariants verified across all realistic paths.
- Fix wave commit 8e6c6c1 applied: XFO/CSP false-positive suppression, ScanRunner key() hoist,
  SocketCertificateFetcher failure-path test + rationale comment, command single-query.
- Full suite: 28/28 tests, 62 assertions.

## Deferred to Plan 1b / Plan 2 (from final review, NOT blockers)
- ExposedPathsCheck soft-404 heuristic: baseline-404 comparison (over-reports now; safe direction).
- Drop redundant findings.store_id/scan_id explicit indexes; add composite (store_id,fingerprint).
- findings.advisory_id -> real FK to advisory_cache (Plan 2 wires advisory matching).
- scans.error / 'failed' status: populate on fatal path when queues land (Plan 5/6).
- Index store_scan_settings.(enabled,next_due_at) for the 10k dispatch query (Plan 5).
- Deepen checks: CSP looseness, HSTS-on-http, TLS hostname/chain + non-443 port (Plan 1b).
- Prober cosmetic: redundant allow_redirects / config default (optional).
