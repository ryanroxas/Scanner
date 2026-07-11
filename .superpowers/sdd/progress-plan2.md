# SDD Progress Ledger — Plan 2 (Advisory Pipeline)

Plan: docs/superpowers/plans/2026-07-11-scanner-advisory-pipeline.md
Branch: feat/scanner-advisory (off main). Implementation NOT on main.

## Tasks
- [x] Task 1: composer/semver + value objects
- [x] Task 2: ComposerVersionComparator [+throw-contract docs]
- [x] Task 3: NpmVersionComparator
- [x] Task 4: VersionMatcher (interval containment)
- [x] Task 5: AdvisoryRepository (idempotent upsert)
- [x] Task 6: OsvSource (OSV normalization) + HttpOsvRecordSource
- [x] Task 7: AdvisorySyncJob + scanner:advisory-sync command + wiring
Task 1: complete (commit 0290243, review clean; composer/semver 3.4.4)
Task 2: complete (commit c121be8 + docs 1d40c8e, review clean; NOTE: brief reference code was buggy  14 composer/semver Comparator uses raw version_compare, so VersionParser::normalize() is REQUIRED; throw-on-malformed is intentional, handled by Task 4 VersionMatcher catch(Throwable))
Task 3: complete (commit d8e106a, review clean; 5 edge cases verified via php -r. NOTE for Task 4/final: npm comparator does NOT throw on malformed input  14 coerces to 0.0.0 (unlike Composer which throws); the Task 4 unparseable test uses Composer ecosystem so it exercises the catch. Minor test-coverage gaps (symmetry/missing-patch) verified correct manually.)
Task 4: complete (VersionMatcher; 6 tests, full suite 40/40 green; try/catch(Throwable) around each range check degrades a single unparseable version to "not in this range" rather than aborting the scan, per the throw-contract documented in Task 2/3.)
Task 4: complete (commit 1f4e86c, review clean; all 5 boundary probes runtime-verified correct, degrade scope confirmed)
Task 5: complete (commit 0a92045, review clean)
Task 6: complete (OsvSource + AdvisorySource/OsvRecordSource interfaces + HttpOsvRecordSource; 2 tests covering composer normalization incl. introduced:"0"→null and severity lowercasing, and npm ecosystem filtering incl. last_affected→inclusive fixed; full suite 44/44 green; HttpOsvRecordSource is network/zip glue, intentionally not unit-tested per class comment, same rationale as SocketCertificateFetcher)
Task 6: complete (commit 168b4f7 + fix fe21dd0, review clean; event-pairing verified via php -r incl. disjoint intervals; fixed 2 temp-file leaks + cvss cast)
Task 7: complete (AdvisorySyncJob + scanner:advisory-sync command + OsvSource/OsvRecordSource wiring in ScannerServiceProvider; 2 tests covering multi-source/multi-ecosystem sync and per-source×ecosystem failure isolation without cache wipe or abort; full suite 46/46 green; Plan 2 complete)
Task 7: complete (commit 9353109, review clean; per source×ecosystem isolation verified, no cache-wipe path, Plan 1 wiring intact)

## FINAL REVIEW (opus, whole-branch) — blockers found & fixed, re-verified
- #1 CRITICAL false-positive: OSV GIT ranges (SHA bounds) coerced by npm intval -> phantom versions. FIXED (b3b71e0): skip non-ECOSYSTEM/SEMVER range types.
- #3 CRITICAL missed-CVE: two affected[] blocks same package collided on upsert key. FIXED (b3b71e0): merge ranges per package per record.
- #2 IMPORTANT: NpmVersionComparator coerced malformed->0.0.0. FIXED (b3b71e0): throw on non-semver, VersionMatcher degrades.
- Re-review regression: numeric npm package name -> int array key -> TypeError aborts batch. FIXED (1ce9439): (string) cast + test.
- All fixes independently re-probed via php -r; full suite 51/51.

## Deferred to Plan 2b / 3 (fast-follow, non-blockers)
- GitHub Advisory + NVD AdvisorySource implementations (Plan 2b).
- AdvisoryRepository read/hydration path (forPackage -> VersionRange[]) needed by Plan 3 SBOM check.
- AdvisorySyncCommand: return FAILURE exit code if any outcome is an error (cron observability).
- AdvisorySyncJob per-record try/catch so one bad record doesn't drop the batch; richer error string (exception class).
- ShouldQueue is vestigial until scheduling lands (Plan 5).
- findings.advisory_id -> real FK to advisory_cache.
