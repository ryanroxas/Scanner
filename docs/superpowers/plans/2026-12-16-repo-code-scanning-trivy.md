# Repository Code Scanning (Trivy) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Attach a source repository to a Site so its scans also run Trivy (dependencies, secrets, misconfiguration) against a shallow clone, with results in a new Code category.

**Architecture:** `ScanRunner` opens a per-scan `RepoWorkspace` (shallow clone) before the check loop when a code check will run, threads it to checks through `SiteTarget`, and always deletes it afterwards. Trivy runs once per workspace (memoised on the workspace); three thin checks slice its JSON. Lockfiles in the clone feed the existing composer/npm audits.

**Tech Stack:** Laravel 13, PHP 8.4, PHPUnit (`php artisan test`), Laravel `Process`, git, Trivy CLI, Blade/Tailwind, Docker (FrankenPHP).

**Spec:** `docs/superpowers/specs/2026-12-16-repo-code-scanning-trivy-design.md`

## Global Constraints

- The repo access token must never appear in: logs, finding title/detail, exception messages persisted anywhere, rendered HTML, process argv, the clone URL, or the clone's `.git/config`.
- Secret findings store file, line, rule id/title and a redacted match (first 4 chars of Trivy's `Match` + `…`) only — never `Code.Lines` or the full `Match`.
- `repo_url` must be `https://`, with no userinfo (`user:pass@`). Branch: `^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]{1,200}$`.
- A repo-less site never lists code checks in `checks_run`.
- Workspaces live under `config('scanner.repo.workspace_path')` (default `storage_path('app/repo-workspaces')`), one dir per scan id, deleted in `finally`; dirs older than `scanner.scan_lock_seconds` are swept before each new clone.
- Defaults: clone timeout 120s, repo max 500 MB, Trivy timeout 300s, `scan_lock_seconds` 900, queue `retry_after` 960.
- Token username blank ⇒ `x-access-token`.
- Severity map: CRITICAL→Critical, HIGH→High, MEDIUM→Medium, LOW→Low, anything else→Info.
- Run the whole suite (`php artisan test`) green before every commit; baseline is 311 passing.

## Review Focus

1. `repo_url` with embedded credentials (`https://u:tok@github.com/x.git`) → validation error, never stored (Task 3 test).
2. Changing the repo URL's host while leaving the token field blank → stored token cleared, so the old token is never sent to the new host (Task 3 test).
3. git failure stderr that echoes the URL or token → message scrubbed before it reaches a finding or log (Task 4 test).
4. Trivy JSON with `Results` absent/`null`, or a Result with no `Vulnerabilities`/`Secrets`/`Misconfigurations` key (Trivy omits them when empty) → zero findings, not an error (Task 5 test).
5. Previous scan with `checks_run = null` (pre-existing scans) → resolved-diff behaves exactly as before (Task 2 test).

---

### Task 1: Code category, catalog entries and templates

**Files:**
- Modify: `app/Scanner/Checks/CheckCategory.php`
- Modify: `app/Scanner/Checks/CheckCatalog.php`
- Modify: `app/Scanner/Checks/ScanTemplate.php`
- Test: `tests/Feature/Scanner/ScanTemplateTest.php`

**Interfaces:**
- Produces: `CheckCategory::CODE = 'code'` (META: label `Code`, blurb `Dependencies, secrets and misconfiguration in the site's repository.`, accent `#f43f5e`), ordered directly after `SECURITY`.
- Produces: catalog keys `code_dependencies` ("Vulnerable dependencies (repository)"), `code_secrets` ("Committed secrets"), `code_misconfig` ("IaC / Dockerfile misconfiguration"); group `Code`, type passive, category `code`.
- Produces: `CheckCatalog::codeKeys(): string[]`.
- Produces: template `code` (label `Code`, description `Repository only — Trivy dependencies, secrets and misconfiguration, plus Composer/npm advisories. Needs a source repository.`, active false), placed after `dependencies`.

- [ ] **Step 1: Write failing tests** in `ScanTemplateTest`:
  - `test_full_includes_security_and_code_checks`: `checksFor('full')` contains `tls_config`, `code_secrets`; equals `array_merge(securityKeys(), codeKeys())` as a set.
  - `test_health_excludes_code_checks`: `checksFor('health')` contains none of `codeKeys()`, and still contains `seo_title`.
  - `test_code_template_runs_code_checks_and_sbom_audits`: `checksFor('code')` equals set `[code_dependencies, code_secrets, code_misconfig, composer_audit, npm_audit]`.
  - `test_standard_and_lite_do_not_include_code_checks`.
  - `test_everything_includes_code_checks`.
  - `test_code_category_follows_security`: `CheckCategory::keys()[1] === 'code'`.
- [ ] **Step 2:** `php artisan test --filter=ScanTemplateTest` → new tests FAIL.
- [ ] **Step 3:** Implement. `healthKeys()` = categories not in `[SECURITY, CODE]`; `checksFor`: `'full' => array_merge(securityKeys(), codeKeys())`, `'code' => [...codeKeys(), 'composer_audit', 'npm_audit']`.
- [ ] **Step 4:** `php artisan test` → all pass (report/dashboard tests iterate `CheckCategory::keys()`; fix any count assertions that hard-code five categories).
- [ ] **Step 5:** Commit `feat(checks): code category, catalog entries and Code template`.

### Task 2: Resolved-diff only for checks that ran

**Files:**
- Modify: `app/Scanner/Reporting/ReportBuilder.php:27-48`
- Test: `tests/Feature/Scanner/Reporting/ReportBuilderTest.php`

**Interfaces:**
- Produces: a previous finding is listed in `resolvedFindings` only if its `check_key` ran *cleanly* in the current scan. Ran cleanly = in current `checks_run` and has no `Severity::Error` finding in the current scan. If current `checks_run` is `null`, every key counts as ran (legacy behaviour).

- [ ] **Step 1: Write failing tests:**
  - `test_finding_not_resolved_when_its_check_did_not_run`: prev scan has `code_secrets` High finding; current scan `checks_run = ['tls_config']`, no findings → `resolvedFindings === []`.
  - `test_finding_not_resolved_when_its_check_errored`: current `checks_run` includes `code_secrets` and has an Error finding for `code_secrets` → not resolved.
  - `test_finding_resolved_when_check_ran_cleanly`: current `checks_run = ['code_secrets']`, no findings → one resolved.
  - `test_legacy_null_checks_run_keeps_old_behaviour`: current `checks_run = null`, no findings → previous finding resolved.
- [ ] **Step 2:** `php artisan test --filter=ReportBuilderTest` → new tests FAIL.
- [ ] **Step 3:** Implement the filter in `build()`.
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `fix(report): only resolve findings whose check actually ran`.

### Task 3: Site repository settings (model + edit page)

**Files:**
- Create: `database/migrations/2026_12_16_000001_add_repository_to_sites.php`
- Create: `app/Scanner/Code/RepoSpec.php`
- Modify: `app/Models/Site.php`
- Modify: `app/Http/Controllers/Admin/SiteController.php` (`update`)
- Modify: `resources/views/admin/sites/edit.blade.php`
- Test: `tests/Feature/Admin/SiteEditTest.php`, `tests/Feature/Scanner/DataModelTest.php`

**Interfaces:**
- Produces: `sites.repo_url` (string 500, null), `repo_branch` (string 200, null), `repo_username` (string 100, null), `repo_token` (text, null). `Site`: `repo_token` cast `encrypted`, in `$hidden`; the four fields fillable.
- Produces: `final readonly class RepoSpec { __construct(public string $url, public ?string $branch, public string $username, public ?string $token) }`.
- Produces: `Site::repoSpec(): ?RepoSpec` — null when `repo_url` empty; username falls back to `x-access-token`.
- Form fields: `repo_url`, `repo_branch`, `repo_username`, `repo_token` (password input, never pre-filled), `repo_token_remove` (checkbox).

- [ ] **Step 1: Write failing tests** (SiteEditTest unless noted):
  - `test_saves_repository_settings_and_encrypts_token`: PUT with url/branch/token → `repo_token` raw DB value ≠ token; `$site->repo_token === token`.
  - `test_blank_token_keeps_existing_token`.
  - `test_remove_token_checkbox_clears_token`.
  - `test_clearing_repo_url_clears_branch_username_and_token`.
  - `test_changing_repo_host_with_blank_token_clears_token` (Review Focus 2): stored token for github.com; update URL to gitlab.com, token blank → token null.
  - `test_rejects_non_https_repo_url`: `http://`, `ssh://git@x/y`, `file:///etc`, `git@github.com:x/y.git` → validation error on `repo_url`.
  - `test_rejects_repo_url_with_credentials` (Review Focus 1): `https://u:tok@github.com/x.git` → error; nothing stored.
  - `test_rejects_unsafe_branch`: `-upload-pack=x`, `a..b`, `main;rm` → error on `repo_branch`.
  - `test_edit_page_never_renders_token`: GET edit → response does not contain the token string; shows "Token saved" hint when one is set.
  - DataModelTest `test_repo_spec_defaults_username`.
- [ ] **Step 2:** `php artisan test --filter='SiteEditTest|DataModelTest'` → FAIL.
- [ ] **Step 3:** Implement migration, model, `RepoSpec`, controller validation (`repo_url`: nullable, url, max 500, `starts_with:https://`, closure rejecting `parse_url` user/pass; branch regex from Global Constraints) and token rules, and a "Source repository" panel on the edit page above "Scan profile", matching the existing panel styling, with the hint "Needed for the Code checks. Token only for private repos." In the "Will scan" preview, when the selected template includes code checks and the site has no `repo_url`, show "Code checks are skipped until a source repository is set."
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `feat(sites): attach a source repository to a site`.

### Task 4: Clone workspace

**Files:**
- Create: `app/Scanner/Code/GitCommandBuilder.php`, `RepoCloner.php` (interface), `GitRepoCloner.php`, `RepoCloneException.php`, `RepoWorkspace.php`, `RepoWorkspaceManager.php`
- Modify: `config/scanner.php` (add `repo` block), `app/Scanner/ScannerServiceProvider.php` (bind `RepoCloner` → `GitRepoCloner`)
- Test: `tests/Unit/Scanner/Code/GitCommandBuilderTest.php`, `tests/Feature/Scanner/Code/RepoWorkspaceManagerTest.php`

**Interfaces:**
- Consumes: `RepoSpec` (Task 3).
- Produces: `GitCommandBuilder::build(RepoSpec $spec, string $dest): array{argv: list<string>, env: array<string,string>}`.
  - argv: `[git, -c, protocol.allow=never, -c, protocol.https.allow=always, -c, core.hooksPath=/dev/null, clone, --depth=1, --single-branch, --no-tags, --no-recurse-submodules, (--branch, X)?, --, url, dest]`.
  - env: `GIT_TERMINAL_PROMPT=0`, `GIT_ASKPASS=/bin/true`. With a token, also `GIT_CONFIG_COUNT=1`, `GIT_CONFIG_KEY_0=http.extraHeader`, `GIT_CONFIG_VALUE_0=Authorization: Basic base64(username:token)`.
- Produces: `interface RepoCloner { public function clone(RepoSpec $spec, string $dest): void; }` — throws `RepoCloneException` with a scrubbed message (token, its base64 header form and the URL userinfo replaced with `***`).
- Produces: `final class RepoWorkspace { __construct(public readonly string $path); public function memo(string $key, callable $fn): mixed }`.
- Produces: `RepoWorkspaceManager::open(RepoSpec $spec, int $scanId): RepoWorkspace` (sweep stale → clone → size guard; on any failure delete dir and throw `RepoCloneException`), `close(RepoWorkspace $ws): void` (recursive delete, never throws).
- Config: `scanner.repo.{workspace_path, clone_timeout=120, max_mb=500, git_binary='git'}` with `SCANNER_REPO_*` env overrides.

- [ ] **Step 1: Write failing tests:**
  - `test_token_never_in_argv`: argv imploded contains neither the token nor its base64.
  - `test_token_sent_as_basic_auth_header_via_env`: decode `GIT_CONFIG_VALUE_0` → `username:token`.
  - `test_no_auth_env_without_token`; `test_branch_flag_only_when_set`; `test_url_follows_double_dash`.
  - Manager (with a fake `RepoCloner` that writes files into `$dest`): `test_open_clones_into_scan_dir`, `test_close_deletes_workspace`, `test_open_sweeps_stale_workspaces` (touch an old dir with mtime older than `scan_lock_seconds`), `test_oversized_repo_is_rejected_and_deleted` (max_mb set to 0, write 1 KB).
  - `test_clone_error_message_is_scrubbed` (Review Focus 3): `GitRepoCloner` with `git_binary` pointed at a fixture script (`tests/fixtures/fake-git.sh`) that echoes its env header and the URL to stderr and exits 128 → exception message contains neither token nor base64.
- [ ] **Step 2:** Run `php artisan test --filter='GitCommandBuilderTest|RepoWorkspaceManagerTest'` → FAIL.
- [ ] **Step 3:** Implement. `GitRepoCloner` uses `Process::env($env)->timeout(clone_timeout)->run($argv)`, then strips `remote.origin.url` userinfo (none expected) — no token ever written to `.git/config` because auth is env-only.
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `feat(code): shallow-clone workspace for repository scanning`.

### Task 5: Trivy runner and report parser

**Files:**
- Create: `app/Scanner/Code/TrivyScanner.php` (interface), `ProcessTrivyScanner.php`, `TrivyReport.php`, `TrivyException.php`
- Modify: `config/scanner.php` (add `trivy` block), `ScannerServiceProvider` (bind `TrivyScanner` → `ProcessTrivyScanner`)
- Test: `tests/Unit/Scanner/Code/TrivyReportTest.php`, `tests/Unit/Scanner/Code/ProcessTrivyScannerTest.php`, fixtures `tests/fixtures/trivy/{full.json,empty-results.json,no-results-key.json}`

**Interfaces:**
- Produces: `interface TrivyScanner { public function scan(RepoWorkspace $ws): TrivyReport; }` — `ProcessTrivyScanner` memoises via `$ws->memo('trivy', …)` so three checks share one run.
- Produces: `TrivyReport::fromJson(string $json): self` (throws `TrivyException` on invalid JSON); `vulnerabilities(): list<array{target: string, item: array}>`, `secrets()`, `misconfigurations()` (only `Status === 'FAIL'`).
- Command: `[trivy, fs, --scanners, vuln,secret,misconfig, --format, json, --quiet, --skip-db-update, --skip-java-db-update, --skip-check-update, --offline-scan, --cache-dir, <cache_dir>, <ws->path>]`, timeout `scanner.trivy.timeout`.
- Config: `scanner.trivy.{binary='trivy', timeout=300, cache_dir=storage_path('app/trivy-cache')}` with `SCANNER_TRIVY_*` env overrides.

- [ ] **Step 1: Write failing tests:**
  - `test_parses_vulns_secrets_and_failed_misconfigs` from `full.json` (one of each type, plus one `Status: PASS` misconfig that must be excluded); each item carries its Result `Target`.
  - `test_missing_or_null_results_yields_empty_lists` (Review Focus 4) for both empty fixtures, and a Result lacking all three arrays.
  - `test_invalid_json_throws`.
  - `test_runs_trivy_once_per_workspace`: `Process::fake()`; call `scan()` twice on the same workspace → `Process::assertRanTimes(…, 1)`; asserts argv includes `--skip-db-update` and the workspace path.
  - `test_nonzero_exit_throws_trivy_exception`.
- [ ] **Step 2:** Run the filter → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `feat(code): Trivy runner and report parser`.

### Task 6: Trivy-backed checks

**Files:**
- Create: `app/Scanner/Checks/Code/TrivyCheck.php` (abstract), `CodeDependenciesCheck.php`, `CodeSecretsCheck.php`, `CodeMisconfigCheck.php`
- Modify: `app/Scanner/SiteTarget.php` (add `public ?RepoWorkspace $workspace = null` as 3rd ctor param), `ScannerServiceProvider::CHECKS`
- Test: `tests/Unit/Scanner/Checks/CodeChecksTest.php`

**Interfaces:**
- Consumes: `TrivyScanner`, `TrivyReport` (Task 5); catalog keys (Task 1).
- Produces: `appliesTo($t) = $t->workspace !== null`; `run()` maps report items to `FindingData`:

| check | title | identity | detail keys |
|---|---|---|---|
| `code_dependencies` | `Vulnerable dependency: {PkgName} {InstalledVersion} ({VulnerabilityID})` | `target\|pkg\|installed\|vulnId` | target, package, installed_version, fixed_version, vulnerability_id, title, primary_url |
| `code_secrets` | `Secret committed: {Title} in {target}:{StartLine}` | `target\|ruleId\|startLine` | file, line, rule_id, category, redacted |
| `code_misconfig` | `Misconfiguration: {Title} ({ID}) in {target}` | `target\|id\|startLine` | file, line, id, title, resolution, primary_url |

- [ ] **Step 1: Write failing tests** with a fake `TrivyScanner` returning `TrivyReport::fromJson(fixture)`:
  - `test_not_applicable_without_workspace` for all three.
  - `test_dependency_finding_fields_and_severity_map` (CRITICAL→Critical, UNKNOWN→Info).
  - `test_secret_finding_never_contains_secret`: fixture secret `Match` = `AWS_SECRET_ACCESS_KEY=wJalrXUtnFEMI` and `Code.Lines` containing it → serialised FindingData (title + json_encode(detail)) does not contain `wJalrXUtnFEMI`; `detail.redacted === 'AWS_…'`.
  - `test_identities_stable_across_runs`.
  - `test_misconfig_only_failures`.
- [ ] **Step 2:** Run `--filter=CodeChecksTest` → FAIL.
- [ ] **Step 3:** Implement and register the three classes in `CHECKS`.
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `feat(checks): Trivy dependency, secret and misconfiguration checks`.

### Task 7: Wire the workspace into scans and SBOM audits

**Files:**
- Modify: `app/Scanner/ScanRunner.php`, `app/Scanner/ScannerServiceProvider.php`
- Create: `app/Scanner/Sbom/RepoManifestProvider.php`
- Test: `tests/Feature/Scanner/RepoScanTest.php`

**Interfaces:**
- Consumes: `Site::repoSpec()`, `RepoWorkspaceManager`, `SiteTarget::$workspace`, `CheckCatalog::codeKeys()`.
- Produces: `ScanRunner::__construct(iterable $checks, ?RepoWorkspaceManager $workspaces = null)`. In `run()`, if `$workspaces`, the site has a `repoSpec()` and any code key passes `runsCheck`: `open()` it and build `new SiteTarget($siteId, $url, $ws)` for the loop; `close()` in `finally`. On `RepoCloneException`: for each code check that would otherwise run, add it to `$ran` and persist an Error finding `Repository could not be cloned — {key} could not run` (detail `['error' => scrubbed message]`, identity `repo_unreachable`), mirroring `persistUnreachable`. `composer_audit`/`npm_audit` never trigger a clone.
- Produces: `RepoManifestProvider implements ManifestProvider` — decorates `FilesystemManifestProvider`; when `$target->workspace` is set and the clone root has `composer.lock` or `package-lock.json`, parse those; otherwise delegate. Bound as `ManifestProvider`.

- [ ] **Step 1: Write failing tests** (fake `RepoCloner` bound in the container writing fixture files; fake `TrivyScanner`):
  - `test_repo_less_site_skips_code_checks`: `checks_run` has no code keys; no clone attempted.
  - `test_site_with_repo_runs_code_checks_and_cleans_up`: template `code` → code findings persisted, workspace dir gone afterwards.
  - `test_clone_failure_records_error_per_code_check_and_skips`: cloner throws → 3 Error findings, scan `completed_with_errors`, Trivy never called, dir gone.
  - `test_standard_template_never_clones` on a repo site.
  - `test_composer_audit_uses_clone_lockfile`: clone contains a `composer.lock` with a seeded vulnerable package + advisory → `composer_audit` finding.
  - `test_workspace_deleted_when_a_check_throws`.
- [ ] **Step 2:** Run `--filter=RepoScanTest` → FAIL.
- [ ] **Step 3:** Implement; update the `ScanRunner` binding to pass `RepoWorkspaceManager`.
- [ ] **Step 4:** `php artisan test` → all pass.
- [ ] **Step 5:** Commit `feat(scanner): clone site repositories during scans`.

### Task 8: Deployment, DB updates and job timing

**Files:**
- Modify: `deploy/docker/app.Dockerfile` (runtime stage: `apt-get install -y --no-install-recommends git ca-certificates`; download pinned Trivy release tarball via `ARG TRIVY_VERSION`, verify against the release `checksums.txt`, install to `/usr/local/bin/trivy`; set `TARGETARCH`-aware asset name)
- Create: `app/Console/Commands/TrivyDbUpdateCommand.php` (`scanner:trivy-db-update` → runs `trivy image --download-db-only --cache-dir <cache_dir>` with a 600s timeout; non-zero exit = command failure with stderr)
- Modify: `routes/console.php` (schedule `scanner:trivy-db-update` daily), `deploy/docker/entrypoint-app.sh` (run the update once if `<cache_dir>/db/trivy.db` is missing; failure logs a warning, doesn't block startup)
- Modify: `app/Scanner/Scheduling/ScanSiteJob.php` (`public int $timeout` = `scan_lock_seconds`, set in constructor), `config/scanner.php` (`scan_lock_seconds` default 900), `deploy/docker/entrypoint-queue.sh` (`--timeout=${SCANNER_SCAN_LOCK_SECONDS:-900}`), `deploy/docker-compose.yml` (x-app `environment: DB_QUEUE_RETRY_AFTER: "960"`)
- Modify: `docs/scanner-ops.md` (Repository scanning section: token scopes — read-only contents; Trivy DB cadence; one-worker trade-off and adding a second `queue-worker` replica), `tests/deploy/compose-smoke.sh` (assert `git --version` and `trivy --version` in the queue-worker container)
- Test: `tests/Feature/Scanner/Scheduling/ScheduleRegistrationTest.php`, `ScanSiteJobTest.php`, `tests/Feature/Console/TrivyDbUpdateCommandTest.php`

**Interfaces:**
- Consumes: `scanner.trivy.*` config (Task 5).

- [ ] **Step 1: Write failing tests:** `test_trivy_db_update_scheduled_daily`; `test_job_timeout_matches_scan_lock` (config 900 → `$timeout === 900`); `test_db_update_runs_trivy_download` with `Process::fake()` asserting argv and cache dir; `test_db_update_fails_on_nonzero_exit`.
- [ ] **Step 2:** Run the filter → FAIL.
- [ ] **Step 3:** Implement code, Docker and doc changes.
- [ ] **Step 4:** `php artisan test` → all pass; `docker build -f deploy/docker/app.Dockerfile .` succeeds and `docker run --rm --entrypoint trivy jrox-scanner-app:latest --version` prints the pinned version.
- [ ] **Step 5:** Commit `feat(deploy): ship git + Trivy, daily DB update, longer scan jobs`.
