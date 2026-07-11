# SDD Progress Ledger — Plan 2 (Advisory Pipeline)

Plan: docs/superpowers/plans/2026-07-11-scanner-advisory-pipeline.md
Branch: feat/scanner-advisory (off main). Implementation NOT on main.

## Tasks
- [ ] Task 1: composer/semver + Ecosystem/VersionRange/AdvisoryData value objects
- [ ] Task 2: ComposerVersionComparator (composer/semver)
- [ ] Task 3: NpmVersionComparator (semver precedence)
- [ ] Task 4: VersionMatcher (interval containment)
- [ ] Task 5: AdvisoryRepository (idempotent upsert)
- [ ] Task 6: OsvSource (OSV normalization) + HttpOsvRecordSource
- [ ] Task 7: AdvisorySyncJob + scanner:advisory-sync command + wiring
