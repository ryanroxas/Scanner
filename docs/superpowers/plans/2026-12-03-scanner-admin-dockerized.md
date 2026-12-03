# Scanner Admin UI + Dockerized Caddy Deployment — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the JROX Scanner an authenticated Blade admin website (view scans, view a scan's vulnerabilities, trigger scans, manage stores) served by a Docker Compose stack (Caddy edge + FrankenPHP + queue + scheduler) on the reused AWS EC2 box, locked to one IP over TLS.

**Architecture:** Laravel admin controllers + Blade views (server-rendered, Tailwind 4 via Vite). A Caddy edge container terminates TLS on 443 with a mounted self-signed cert and basic-auth, reverse-proxying to a classic (non-worker) FrankenPHP app container; queue-worker and scheduler run the same image. SQLite on a named volume. The v1 Terraform/ephemeral wrapper is reused; `provision.sh`/`deploy-scanner.sh` are retargeted from PHP/nginx/systemd to Docker.

**Tech Stack:** Laravel 13 / PHP 8.4, Blade + Tailwind 4 (Vite), Docker Compose, Caddy 2, FrankenPHP (`dunglas/frankenphp:php8.4`), SQLite, Terraform (AWS EC2), bash.

**Spec:** `docs/superpowers/specs/2026-12-03-scanner-admin-dockerized-design.md`

## Global Constraints

- **PHP 8.4** via the FrankenPHP base image; **no ondrej PPA**; no `laravel/octane` (classic FrankenPHP serving).
- **APP_ENV=production, APP_DEBUG=false** in the deployed stack (tests still run `APP_ENV=testing`, sqlite `:memory:`).
- **SQLite** at `DB_DATABASE=/data/database.sqlite` on a named volume mounted at `/data`; `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`.
- **Edge TLS:** Caddy serves a **mounted operator-held self-signed cert+key** for the fixed hostname `scanner.local` (not Caddy's auto internal CA).
- **Edge auth:** Caddy `basic_auth` on all routes; bcrypt hash from env `SCANNER_BASIC_AUTH_HASH`; plaintext never committed.
- **EC2 security group:** ingress **22 and 443 from `var.operator_cidr` only**; egress all; only the edge publishes `443:443`; app/queue/scheduler publish no host ports.
- **Disposable data:** volumes wiped on `down` (and `rebuild`'s teardown); persist across `update`.
- **Instance `t3.small`; provisioning adds ≥2 GB swap** before any image build.
- **Proxy trust:** `trustProxies(at: '*')` honoring `X-Forwarded-Proto`/`-Host`.
- **Secrets:** operator-held git-ignored `deploy/secrets/scanner.env` (+ `scanner.crt/key`); `APP_KEY` generated once and stable across rebuilds.
- Commit attribution lines (Co-Authored-By + Claude-Session) on every commit.

## Review Focus

- **Edge auth blocks unauthenticated requests.** A request to any admin path without the basic-auth credential must get 401, with it 200. Exercised by Task 3's compose smoke test (401 then 200), not by the Laravel feature tests (which bypass the edge).
- **HTTPS redirect / secure cookies behind Caddy.** With `trustProxies` + Caddy's `X-Forwarded-Proto: https`, a POST (create-store, run-scan) must redirect to `https://scanner.local/...`, not `http://`. Exercised by Task 3's smoke test (POST then follow redirect scheme), since feature tests run over http.
- **Scan detail with no findings / error status.** `/scans/{scan}` for a scan with zero findings or `status=error` must render 200 with an empty state, not divide-by-zero or crash on `summary_counts` being null. Pinned in Task 1.
- **Run-scan targets the `scans` queue.** `POST /stores/{store}/scan` must dispatch `ScanStoreJob` onto the `scans` queue the worker consumes (`--queue=scans,default`); a default-queue dispatch would never run. Pinned in Task 2.
- **SQLite survives `update`, dies on `down`.** The `/data` volume must persist across a container recreate (update) and be removed by `compose down -v` (down). Exercised by Task 3's smoke test (recreate app, data still present).

---

## Task 1: Admin read views — scans list & scan detail (+ foundations)

**Files:**
- Modify: `routes/web.php` — `/` → redirect to `admin.scans.index`; add `GET /scans`, `GET /scans/{scan}`; remove the `welcome` closure.
- Modify: `bootstrap/app.php:` the `withMiddleware` closure — `$middleware->trustProxies(at: '*');`
- Create: `app/Http/Controllers/Admin/ScanController.php`
- Create: `resources/views/admin/layout.blade.php`, `resources/views/admin/scans/index.blade.php`, `resources/views/admin/scans/show.blade.php`
- Create: `database/factories/StoreFactory.php`, `ScanFactory.php`, `FindingFactory.php`
- Modify: `app/Models/Store.php`, `Scan.php`, `Finding.php` — add `use HasFactory;`
- Modify: `resources/css/app.css` — admin styles only if needed (Tailwind utilities already available)
- Modify: `tests/Feature/ExampleTest.php` — `/` now redirects (expect 302 to `/scans`)
- Test: `tests/Feature/Admin/ScanPagesTest.php`

**Interfaces:**
- Produces: route names `admin.scans.index` (`/scans`), `admin.scans.show` (`/scans/{scan}`); `resources/views/admin/layout.blade.php` (`@yield('content')`); factories `Store`, `Scan`, `Finding` with states for severity/status/`summary_counts`.
- Consumes: `App\Models\{Scan,Finding,Store}`, `App\Scanner\Severity` (`::rank()`, cases), `Scan::$summary_counts` (array cast), `Scan::findings()`.

- [ ] **Step 1: Write the failing tests** in `tests/Feature/Admin/ScanPagesTest.php` (use `RefreshDatabase`):

```php
public function test_root_redirects_to_scans(): void
{ $this->get('/')->assertRedirect('/scans'); }

public function test_index_lists_scans_newest_first_with_severity_counts(): void
// make 2 stores, 3 scans across them with summary_counts e.g. ['critical'=>1,'high'=>2];
// GET /scans → 200; assertSeeText store names and a count; assertSeeInOrder([newest.id, oldest.id]) by created_at desc.

public function test_show_lists_findings_sorted_by_severity_desc(): void
// scan with findings severity Low, Critical, Medium; GET /scans/{scan}
// → 200; assertSeeInOrder([critical title, medium title, low title]).

public function test_show_filters_by_severity_query(): void
// GET /scans/{scan}?severity=critical → assertSeeText(critical title), assertDontSeeText(low title).

public function test_show_renders_empty_state_for_scan_without_findings(): void
// scan status 'error', summary_counts null, no findings; GET /scans/{scan} → 200 (no crash).
```

- [ ] **Step 2: Run the tests, verify they fail** — `php artisan test --filter=ScanPagesTest`
  Expected: FAIL (routes/controller/views + factories missing).

- [ ] **Step 3: Add `use HasFactory;` to `Store`, `Scan`, `Finding`; write the three factories** with sensible defaults and the states the tests use (Finding severity via `Severity`, Scan `summary_counts`/`status`/`trigger`, Store `name`/`primary_url`/`owner_email`).

- [ ] **Step 4: Add `trustProxies(at: '*')` in `bootstrap/app.php`.**

- [ ] **Step 5: Implement routing + `ScanController@index(): View` and `@show(Scan $scan): View`** in `routes/web.php` and `app/Http/Controllers/Admin/ScanController.php`. `index`: scans newest-first with `store` eager-loaded, read counts from `summary_counts`. `show`: findings sorted by `severity->rank()` desc, optional `?severity=` filter; tolerate null `summary_counts`/zero findings.

- [ ] **Step 6: Write `admin/layout.blade.php` + `scans/index.blade.php` + `scans/show.blade.php`** (Tailwind utility classes; no JS framework). Update `ExampleTest` to expect the redirect.

- [ ] **Step 7: Run the tests, verify they pass** — `php artisan test --filter="ScanPagesTest|ExampleTest"` Expected: PASS.

- [ ] **Step 8: Commit** — `git add routes/web.php bootstrap/app.php app/ resources/ database/factories tests/Feature/Admin/ScanPagesTest.php tests/Feature/ExampleTest.php && git commit`

**Completion:** `php artisan test` green (whole suite).

---

## Task 2: Admin store management — list, create, run scan (+ /preview removal)

**Files:**
- Modify: `routes/web.php` — add `GET /stores`, `GET /stores/create`, `POST /stores`, `POST /stores/{store}/scan`; **remove** the `GET /preview/scan/{scan}` route.
- Create: `app/Http/Controllers/Admin/StoreController.php`
- Create: `resources/views/admin/stores/index.blade.php`, `resources/views/admin/stores/create.blade.php`
- Remove: `tests/Feature/Scanner/Reporting/ScanReportPreviewRouteTest.php` (route is gone; rendering is covered by the existing `ScanReportMailTest`/`ReportBuilderTest`).
- Test: `tests/Feature/Admin/StorePagesTest.php`

**Interfaces:**
- Consumes: Task 1's `admin/layout.blade.php` and factories; `App\Scanner\Scheduling\ScanStoreJob` (`dispatch($store, 'on_demand')`, queued onto `scans`); `App\Models\{Store,StoreScanSetting}`.
- Produces: route names `admin.stores.index/create/store/scan`.

- [ ] **Step 1: Write the failing tests** in `tests/Feature/Admin/StorePagesTest.php`:

```php
public function test_index_lists_stores_with_settings(): void
public function test_create_form_renders(): void
public function test_store_creates_store_and_settings(): void
// POST /stores valid (name, primary_url, frequency) → redirect; assertDatabaseHas('stores',…) and
// assertDatabaseHas('store_scan_settings', ['enabled'=>true,'next_due_at'=>…]).
public function test_store_validation_rejects_missing_fields(): void
// POST /stores {} → assertSessionHasErrors(['name','primary_url']).
public function test_run_scan_dispatches_job_on_scans_queue(): void
// Queue::fake(); POST /stores/{store}/scan → assertRedirect('/scans');
// Queue::assertPushed(ScanStoreJob::class, fn($j)=>$j->queue==='scans').
public function test_preview_route_is_removed(): void
// $this->get('/preview/scan/1')->assertNotFound();
```

- [ ] **Step 2: Run the tests, verify they fail** — `php artisan test --filter=StorePagesTest` Expected: FAIL.

- [ ] **Step 3: Implement `StoreController@index/create/store/scan`** and the routes; remove `/preview`. `store`: validate, create Store + `settings()` (enabled true, frequency, `next_due_at=now()`), matching today's `add-store`. `scan`: `ScanStoreJob::dispatch($store, 'on_demand')`, redirect to `admin.scans.index` with a flash.

- [ ] **Step 4: Write `stores/index.blade.php` + `stores/create.blade.php`** (a Run-scan POST button per store; a create form). Delete `ScanReportPreviewRouteTest.php`.

- [ ] **Step 5: Run the tests, verify they pass** — `php artisan test --filter=StorePagesTest` Expected: PASS.

- [ ] **Step 6: Commit** — `git add routes/web.php app/ resources/ tests/ && git rm tests/Feature/Scanner/Reporting/ScanReportPreviewRouteTest.php && git commit`

**Completion:** `php artisan test` green (whole suite) — confirms the `/preview` removal broke nothing.

---

## Task 3: Dockerized stack + compose smoke test

> TDD exception (per the v1 precedent): the deliverables are a Dockerfile, entrypoints, a Caddyfile, and a compose file — configuration, not unit-testable logic. The behavioral proof is a compose smoke test that boots the real stack locally and asserts the Review-Focus edge behaviors. Record this as a Ruling at task start.

**Files:**
- Create: `deploy/docker/app.Dockerfile` (multi-stage: `node:22` assets → composer vendor → `dunglas/frankenphp:php8.4` runtime, classic serving, PHP ext `pdo_sqlite mbstring` etc., `memory_limit=512M`).
- Create: `deploy/docker/entrypoint-app.sh` (ensure `/data/database.sqlite`; `migrate --force`; `config:cache`/`route:cache`/`view:cache`; exec frankenphp serving `public/` on :8000), `entrypoint-queue.sh` (`queue:work --queue=scans,default --tries=1 --max-time=3600`), `entrypoint-scheduler.sh` (`schedule:work`).
- Create: `deploy/docker/Caddyfile` (`scanner.local` → `tls /certs/scanner.crt /certs/scanner.key`; `basic_auth` with `{$SCANNER_BASIC_AUTH_USER} {$SCANNER_BASIC_AUTH_HASH}`; `reverse_proxy app:8000` with `header_up X-Forwarded-Proto https`; HTTP→HTTPS redirect).
- Create: `deploy/docker-compose.yml` (services `caddy` [publishes 443:443, mounts certs + Caddyfile], `app`, `queue-worker`, `scheduler`; `healthcheck` on app `/up`; volumes `scanner-data`, `scanner-storage`, `caddy-data`, `caddy-config`; `restart: unless-stopped`).
- Modify: `deploy/env.scanner.tmpl` → stack env (APP_ENV=production, APP_DEBUG=false, DB at `/data`, APP_URL=https://scanner.local, MAIL_MAILER=log).
- Remove: `deploy/systemd/`, `deploy/nginx/` (superseded by the compose stack).
- Test: `tests/deploy/compose-smoke.sh` (committed; runnable locally where Docker exists).

**Interfaces:**
- Consumes: the admin routes from Tasks 1–2 (the smoke test hits `/scans`); `/up` health route; `scanner:scan` command.
- Produces: `deploy/docker-compose.yml` service names (`caddy`,`app`,`queue-worker`,`scheduler`) and the `scanner-data` volume name — consumed by Task 4's wrapper.

- [ ] **Step 1: Write the smoke test** `tests/deploy/compose-smoke.sh` (asserts, in order):
  - generate a throwaway self-signed `scanner.crt/key` + a `caddy hash-password` hash;
  - `docker compose -f deploy/docker-compose.yml up -d --build`; wait for app health;
  - `curl -k https://localhost/scans` **without** creds → **401**;
  - `curl -k -u operator:PASS https://localhost/scans` → **200** and body contains the scans page;
  - seed a store + run `compose exec app php artisan scanner:scan <id>`; `curl -k -u … /scans/<scanId>` → **200** with a finding;
  - `curl -sko /dev/null -w '%{http_code}' http://localhost/scans` → **301/308** (HTTPS redirect);
  - `docker compose up -d --force-recreate app`; re-query the scan → **still present** (volume persisted);
  - `docker compose down -v`.

- [ ] **Step 2: Run it, verify it fails** — `bash tests/deploy/compose-smoke.sh` Expected: FAIL (no Dockerfile/compose yet).

- [ ] **Step 3: Write the Dockerfile, entrypoints, Caddyfile, compose file, env template;** remove `deploy/systemd` + `deploy/nginx`.

- [ ] **Step 4: Run the smoke test, verify it passes** — `bash tests/deploy/compose-smoke.sh` Expected: all assertions PASS. Redirect long build output to a file in the workspace; read the tail.

- [ ] **Step 5: Commit** — `git add deploy/docker deploy/docker-compose.yml deploy/env.scanner.tmpl tests/deploy && git rm -r deploy/systemd deploy/nginx && git commit`

**Completion:** `tests/deploy/compose-smoke.sh` green on this machine; its output recorded.

---

## Task 4: Infra wrapper — Terraform 443, provision.sh (docker + swap), deploy-scanner.sh verbs + secrets/cert

> TDD exception as in Task 3: Terraform + bash. Proof = `terraform validate`/`fmt`, `bash -n`, and stubbed behavioral tests (no AWS). Record the Ruling.

**Files:**
- Modify: `deploy/terraform/main.tf` — add a `443` ingress rule from `var.operator_cidr` to the security group (alongside the existing `22`).
- Modify: `deploy/provision.sh` — install Docker Engine + compose plugin; add ≥2 GB swap (guarded/idempotent) before building; keep `apt-get upgrade -y`; write the stack `.env`; `docker compose -f … up -d --build`; drop PHP/nginx/systemd-app install.
- Modify: `deploy-scanner.sh` — retarget verbs to compose; add `cert`; implement the secrets flow.
- Create: `deploy/secrets/.gitignore` (ignore everything but itself).
- Test: `tests/deploy/wrapper-checks.sh` (extends the v1 lint/drift checks).

**Interfaces:**
- Consumes: Task 3's `deploy/docker-compose.yml` (verbs call `docker compose`), the `scanner-data` volume name, the Caddyfile env vars (`SCANNER_BASIC_AUTH_USER/HASH`).
- Produces: operator-facing CLI (`up/update/rebuild/down/ssh/tunnel/logs/scan/add-store/cert`).

- [ ] **Step 1: Write the checks** `tests/deploy/wrapper-checks.sh`:
  - `terraform -chdir=deploy/terraform validate` → success; `fmt -check`.
  - the SG has a `443` ingress referencing `var.operator_cidr` (grep main.tf).
  - `bash -n deploy-scanner.sh deploy/provision.sh` OK; every verb in a usage list.
  - **cert/secrets (stubbed):** running the `cert` path with a temp `deploy/secrets` creates `scanner.crt`, `scanner.key`, and `scanner.env` containing `APP_KEY=` and `SCANNER_BASIC_AUTH_HASH=`; a **second** run does **not** overwrite them (idempotent / stable `APP_KEY`).
  - **drift abort (from v1, stubbed terraform):** `update` aborts non-zero when `terraform plan` reports drift (exit 2).
  - provision adds swap (grep for the swap stanza) and installs docker (grep).

- [ ] **Step 2: Run it, verify it fails** — `bash tests/deploy/wrapper-checks.sh` Expected: FAIL.

- [ ] **Step 3: Implement** the Terraform 443 rule, `provision.sh` (docker + swap + compose up), and `deploy-scanner.sh` verbs + secrets/cert flow (generate missing `APP_KEY`/hash into `deploy/secrets/scanner.env`; rsync `scanner.env` + `scanner.{crt,key}` to the box compose dir; print the `/etc/hosts` line for `scanner.local` → public IP and the cert-trust reminder). `update`→`compose build app` + `up -d` + `migrate --force` + cache clear; `rebuild`→`down -v` + `build --pull` + `up -d`; `down`→`compose down -v` + `terraform destroy`.

- [ ] **Step 4: Run the checks, verify they pass** — `bash tests/deploy/wrapper-checks.sh` Expected: PASS.

- [ ] **Step 5: Commit** — `git add deploy/terraform deploy/provision.sh deploy-scanner.sh deploy/secrets/.gitignore tests/deploy/wrapper-checks.sh && git commit`

**Completion:** `tests/deploy/wrapper-checks.sh` green; `terraform validate` success.

---

## Task 5 (BLOCKED — operator-run): real-AWS acceptance

Not executed in this plan: requires the operator's AWS credentials + default VPC and is a billable external action. After merge, the operator runs: `./deploy-scanner.sh cert` → `up` → add a hosts line → trust `scanner.crt` → browse `https://scanner.local/scans` → log in with the basic-auth credential → **Run scan now** → verify findings render → `down`. Ledger this as BLOCKED, mirroring the v1 Task 4.

---

## Self-review notes

- **Spec coverage:** admin pages (§7.4) → Tasks 1–2; Docker/Caddy/FrankenPHP topology + build + TLS + persistence (§7.1–7.3) → Task 3; SG 443, provision swap/docker, wrapper verbs, secrets/cert (§5, §7.5–7.7) → Task 4; real-AWS (§10 v1 parallel) → Task 5. Auth (§7.6) is edge-only config, delivered + proven in Task 3 (401/200).
- **Type consistency:** route names and factory/model names are introduced in Task 1 and reused by Task 2; compose service/volume names introduced in Task 3 and consumed by Task 4.
- **Review Focus:** each of the five lines maps to a named test step (Tasks 1–3).
- **Proportion:** infra tasks describe file responsibilities + smoke-test assertions rather than full file contents, per the config TDD-exception.
