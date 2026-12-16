# Repository code scanning with Trivy — design

Date: 2026-12-16
Status: approved (approach + scope agreed in conversation)

## Intent

Let an operator attach a site's source repository to that Site, so a scan covers
the code behind the site as well as the live URL. Trivy inspects the repo for
vulnerable dependencies, committed secrets and infrastructure misconfiguration.
Results land in the existing scan page, report and email; nothing new to learn.

Secondary win: the existing `composer_audit` / `npm_audit` checks read lockfiles
from `storage/app/manifests/{site_id}/`, but nothing ever writes there, so today
they silently no-op. A cloned repo gives them real lockfiles.

## Goals

- Per-site repo URL, branch, optional access token (encrypted), editable on the
  Site edit page.
- "Scan now" and scheduled scans include code checks when the site has a repo
  and its template includes them. No separate button or flow.
- Three Trivy-backed checks: vulnerable dependencies, secrets, misconfiguration.
- Code findings appear under a new **Code** category tab in scan view/report,
  with the same fingerprint/resolution tracking as web findings.
- Composer/npm audit checks use the clone's lockfiles when a repo is present.

## Non-goals

- Semgrep / true SAST (code-level bug finding). Planned follow-up; it would slot
  into the same Code category and workspace.
- A standalone "Repositories" section, repos not tied to a site, or multiple
  repos per site.
- Webhook / per-commit scanning, PR comments, SSH-key auth, GitHub App auth.

## Anti-goals (failure even if it "works")

- The access token leaking: into logs, findings, exception messages, the edit
  page HTML, the clone's `.git/config`, or process listings shown in errors.
- Secret findings that store the secret itself. Store file, line, rule and a
  redacted match only.
- A repo-less site reporting "code: clean". No repo means code checks do not
  run (they are not listed in `checks_run`), never an empty pass.
- Clones left on disk after a scan, or a hung clone/Trivy wedging the worker.

## Constraints (from the codebase)

- Laravel 13, PHP 8.4, FrankenPHP image `deploy/docker/app.Dockerfile`; single
  queue worker (`queue:work --queue=scans,default`), SQLite.
- Checks implement `App\Scanner\Contracts\Check` (`key`, `appliesTo`, `run`) and
  are listed in `ScannerServiceProvider::CHECKS` and `CheckCatalog`. Categories
  in `CheckCategory`; templates in `ScanTemplate` resolve from the catalog.
- `ScanRunner` loops checks one at a time with per-check error capture; the
  per-site scan lock is bounded by `scanner.scan_lock_seconds` (600s).
- Fingerprint is `sha1(check_key|target url|identity)`.
- No external binaries are run anywhere today; this introduces the first.

## Approaches considered

- **A. Repo attached to Site (chosen).** Reuses scanning, scheduling, report,
  email and dashboard. Fits the app's Site-centred model.
- B. Separate Repositories section. Only worth it for repos unrelated to
  monitored sites; duplicates scan/report UI. Rejected by the user.
- Tool scope: **Trivy only (chosen)** vs Trivy + Semgrep. Semgrep deferred:
  heavier image (Python), noisier findings needing tuning.

## Design

### Data

New columns on `sites` (migration): `repo_url` (nullable string), `repo_branch`
(nullable string; blank = remote default branch), `repo_token` (nullable text,
Laravel `encrypted` cast, `$hidden`). Edit form never echoes the token: a blank
token field keeps the existing one; an explicit "Remove token" checkbox clears it.
Also `repo_username` (nullable string) for token auth; blank defaults to
`x-access-token` (GitHub; also accepted by GitLab with a PAT). Bitbucket
(`x-token-auth`), Gitea or Azure DevOps users set it explicitly. *(Builder call.)*
Validation: `repo_url` must be `https://` (reject `file://`, `ssh`, local paths,
`ext::` etc. — this closes git transport tricks); branch restricted to a safe
ref charset (no leading `-`).

### Workspace (clone once per scan)

`App\Scanner\Code\RepoWorkspace` — prepared once per scan in `ScanRunner`
before the check loop, only if the site has a repo *and* at least one
**code-category** check will run. Composer/npm audits alone never trigger a
clone (so `standard` scans on repo sites cost nothing extra); they use the
clone's lockfiles only when one already exists for the scan. *(Builder call.)*

- `git clone --depth 1 --single-branch [--branch X] --no-tags` into a unique
  dir under `storage/app/repo-workspaces/{scan_id}`, via Laravel `Process` with
  array args (no shell) and a timeout (`scanner.repo.clone_timeout`, default 120s).
- Token passed via an HTTP header (`-c http.extraHeader=Authorization: Basic
  base64("USERNAME:TOKEN")`), set through `GIT_CONFIG_*` env vars, so it is
  never in the URL, argv or `.git/config`. `GIT_TERMINAL_PROMPT=0`,
  `GIT_ASKPASS=/bin/true`, `-c protocol.allow=never -c protocol.https.allow=always`,
  no submodules, `core.hooksPath=/dev/null`.
- Repo size guard (`scanner.repo.max_mb`, default 500): abort if exceeded.
- Always deleted in a `finally` after the check loop. As a backstop against a
  killed worker, workspaces older than `scan_lock_seconds` are swept at the
  start of each workspace preparation.
- On failure: one `Severity::Error` finding "Repository could not be cloned"
  (identity `repo_unreachable`, error text scrubbed of the token) and the
  repo-dependent checks are skipped for that scan.

`SiteTarget` gains a nullable `?RepoWorkspace $workspace` (or `sourcePath`)
so checks can see it.

### Trivy runner

`App\Scanner\Code\TrivyRunner` runs once per workspace and caches the parsed
result on it: `trivy fs --scanners vuln,secret,misconfig --format json --quiet
--skip-db-update --skip-java-db-update --offline-scan --cache-dir <cache> <path>`
with timeout `scanner.trivy.timeout` (default 300s). Binary path
`scanner.trivy.binary` (default `trivy`). Non-zero exit / bad JSON → exception →
existing per-check error finding.

### Checks (category `code`, group "Code")

| key | label | source in Trivy JSON |
|---|---|---|
| `code_dependencies` | Vulnerable dependencies (all ecosystems) | `Results[].Vulnerabilities` |
| `code_secrets` | Committed secrets | `Results[].Secrets` |
| `code_misconfig` | IaC / Dockerfile misconfiguration | `Results[].Misconfigurations` (status FAIL) |

`appliesTo()` = target has a workspace. Severity map: CRITICAL→Critical,
HIGH→High, MEDIUM→Medium, LOW→Low, UNKNOWN→Info. Identities:
deps `target|pkg|installed_version|vuln_id`; secrets `file|rule_id|line`;
misconfig `file|check_id|start_line`. Detail stores file, line, ids, fixed
version, references; secrets store only a redacted match (first 4 chars + `…`).

Overlap with `composer_audit`/`npm_audit` (same packages, OSV vs Trivy DB) is
accepted; they are different check keys. `Dependencies` template keeps the
OSV checks; the new checks are in `code`.

### Lockfiles for existing SBOM checks

New `RepoManifestProvider` decorates `FilesystemManifestProvider`: if the
target has a workspace, read `composer.lock` / `package-lock.json` from the
repo root; otherwise fall back to the staged-manifest directory.

### Category, templates, UI

- `CheckCategory::CODE` ("Code", "Dependencies, secrets and misconfiguration in
  the site's repository."), placed right after Security in display order.
- Template membership *(builder call; fixes a catalog mismatch)*: today `full`
  = `securityKeys()` (category security only) and `health` = every non-security
  category, so a new category would wrongly fall into `health`. Change:
  `full` = security + code; `health` = non-security **and non-code**;
  `everything` = all. New template `code` = code checks + `composer_audit` +
  `npm_audit`. `standard`/`lite`/`dependencies`/`seo` unchanged.
- Edit page: "Source repository" panel (URL, branch, token, remove-token).
  "Will scan" preview notes code checks need a repo configured.
- Scan view/report: Code tab appears automatically from the category.

### Report diff must respect checks that didn't run

`ReportBuilder` marks any previous fingerprint absent from the current scan as
resolved, ignoring `checks_run`. A failed clone would then announce every code
finding as fixed — the false "clean" this design forbids. Change *(builder
call)*: only treat a previous finding as resolved if its `check_key` is in the
current scan's `checks_run`, and a check that ended in a `check_error` /
`repo_unreachable` finding does not count as run for this purpose. This fixes
the same latent issue for web checks.

### Job timing *(builder call)*

Stay inline in the one scan job (keeps one scan → one report/email). Today the
worker has no `--timeout` (Laravel default 60s), `ScanSiteJob` sets no
`$timeout`, and queue `retry_after` is 90s — a slow clone would get the job
killed and retried. Set `ScanSiteJob::$timeout` from `scan_lock_seconds`
(default raised to 900), worker `--timeout` to match, and `retry_after` above
it. Accepted trade-off: with one worker, a long code scan delays other sites'
scheduled scans; ops doc notes adding a second worker if that bites.

### Ops

- Dockerfile: install `git` and a pinned Trivy release (checksum-verified) in
  the runtime stage.
- DB: `scanner:trivy-db-update` command (`trivy image --download-db-only` /
  `--download-java-db-only` style for fs), scheduled daily next to
  `scanner:advisory-sync`; cache dir on a persisted volume
  (`storage/app/trivy-cache`). Scans use `--skip-db-update`; if the DB is
  missing, the first update runs on deploy (entrypoint) so scans don't fail.
- Bump `scan_lock_seconds` guidance in `docs/scanner-ops.md`; clone+Trivy can
  take minutes on large repos.

### Testing

- Unit: Trivy JSON → FindingData mapping for each check (fixture JSON), severity
  map, secret redaction, identity stability.
- Unit: clone command construction — token never in argv/URL, https-only
  validation, branch validation.
- Feature: ScanRunner with a fake workspace/Trivy runner: repo-less site skips
  code checks; clone failure yields one error finding and skips; workspace
  deleted afterwards; RepoManifestProvider prefers clone lockfiles.
- Feature: edit page saves/keeps/removes token; token not rendered.
- Real `git`/`trivy` exercised only in the deploy smoke test.

## Left to the builder

Exact class/file names, migration naming, Trivy version to pin, how the
workspace is threaded to checks (SiteTarget field vs a scoped service), and
report styling of the Code tab.
