# Scanner Admin UI + Dockerized Caddy Deployment — Design

**Date:** 2026-12-03
**Status:** Draft for approval
**Supersedes (runtime layer of):** `docs/superpowers/specs/2026-12-02-aws-ephemeral-deployment-design.md`

## 1. Intent & why

The JROX Scanner is currently headless: scans are triggered by CLI/seeding and
read back only via the report email, a local-only single-scan HTML preview, or
raw SQLite. The operator wants a **private, authenticated website** to **view
scans, view a scan's vulnerabilities, trigger scans on demand, and manage the
stores being scanned** — deployed the way their store app (JEM5) is: **Docker
Compose + Caddy + FrankenPHP**, locked down to a single operator IP, with the
whole stack re-pulled fresh on each rebuild so it stays patched.

This replaces the in-VM runtime we shipped on 2026-12-02 (nginx + php-fpm +
systemd units, reached only over an SSH tunnel) with a containerized stack that
Caddy fronts with TLS on 443. The AWS EC2 + Terraform + ephemeral-instance
wrapper from that work is **kept and extended**, not discarded.

## 2. Goals

- An authenticated admin website served over HTTPS on the deployed box:
  - **Scans list** — all scans, newest first, with store, status, trigger,
    timing, and finding counts by severity.
  - **Scan detail** — a scan's findings, sortable/filterable by severity and
    store, reusing the existing report rendering.
  - **Stores list** — each store, its schedule settings, and a **Run scan now**
    button that dispatches an on-demand scan.
  - **Add store** — enroll a new store (name, URL, schedule) from the UI.
- Runtime matches the store app's pattern: **Docker Compose**, a **Caddy edge**
  (TLS + auth + reverse proxy), a **FrankenPHP** app container, plus
  **queue-worker** and **scheduler** containers.
- **TLS on :443** via a persistent **self-signed certificate** (operator trusts
  it once).
- **Firewall locked to one IP**: the EC2 security group allows **only 22 and 443
  from the operator's /32**. The app container is never exposed directly.
- **Auto-patched on rebuild**: `rebuild` re-pulls base images and re-installs
  dependencies, so the OS, PHP, Caddy, and PHP/JS deps come up current.
- **One-command lifecycle** preserved: `deploy-scanner.sh up | update | rebuild
  | down | ssh | tunnel | logs | add-store | scan`, plus new cert/trust helpers.
- Scan history **persists across update/rebuild** (SQLite on a named volume),
  and is **wiped on `down`** (disposable box, unchanged from v1).

## 3. Non-goals

- No public/multi-user site, no account system, no registration, no roles.
  Access is a single shared credential at the edge.
- No publicly-trusted cert, no domain/DNS, no Let's Encrypt, no Cloudflare.
- No move to DigitalOcean; no fleet, load balancer, or multi-node anything.
- No Postgres/Valkey/pgbouncer. **No Octane**: the app is served by **classic
  FrankenPHP (per-request)**, not worker mode (builder-check decision — a
  read-mostly single-operator admin needs neither the throughput nor the
  cross-request state-leak audit worker mode would require; `laravel/octane` is
  not added).
- No React/Inertia SPA; no API for external clients (Phase 8 remains separate
  and unbuilt).
- No CI/CD auto-deploy (rsync-style `update` only, as in v1).

## 4. Anti-goals (failure even if it "works")

- The admin pages reachable **without** the edge credential, or reachable on any
  port other than 443-from-operator-IP. A full vulnerability enumeration must
  never answer an unauthenticated or wrong-source request.
- Browser trust that breaks on every `rebuild` (forcing re-trust each time).
- Losing scan history on a routine `update`/`rebuild`.
- `APP_DEBUG=true` or stack traces exposed on the site.

## 5. Constraints (pinned — copy verbatim into the plan's Global Constraints)

- **PHP 8.4** runtime via the FrankenPHP base image (e.g. `dunglas/frankenphp`
  on PHP 8.4). composer.lock requires `php >= 8.4.1`; the image satisfies it, so
  **no ondrej PPA** is needed (this is why containerizing is cleaner than v1).
- **APP_ENV=production, APP_DEBUG=false** in the deployed stack.
- **SQLite** at `DB_DATABASE=/data/database.sqlite` on a **named volume mounted
  at `/data`** (not over `database/`, which holds migrations in the image).
  `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`
  (unchanged from v1).
- **Edge TLS**: Caddy serves **a mounted, operator-held self-signed cert+key**
  for a **fixed hostname `scanner.local`**, generated once into
  `deploy/secrets/` (git-ignored), mounted read-only into the edge container. It
  is **not** Caddy's auto-regenerated internal CA, so trust survives rebuilds.
- **Edge auth**: Caddy `basic_auth` on all routes; the bcrypt hash comes from an
  env var the operator sets (plaintext never committed).
- **EC2 security group**: ingress **22 and 443, both from `var.operator_cidr`
  (operator /32) only**; egress all. No other inbound. The app/queue/scheduler
  containers publish **no host ports** (compose-internal network only); only the
  edge publishes `443:443`.
- **Disposable data**: volumes are wiped on `down` (and on `rebuild`'s teardown
  phase); they persist across `update`.
- **Reuse** the v1 Terraform (EC2, ephemeral public IP, SSM-resolved Ubuntu AMI,
  key pair, SG) — extended with the 443 ingress rule.
- **Instance stays `t3.small`**; provisioning adds **≥2 GB swap** so the on-box
  image build (Node/Vite + Composer) does not OOM the 2 GB box (builder-check
  decision — preserves the near-zero-cost disposable posture; a build that still
  OOMs surfaces at `up` time, where the operator can bump `instance_type`).
- **Classic FrankenPHP** serving, no `laravel/octane` (see §3).
- Commit attribution lines (per session policy) on every commit.

## 6. Approaches considered

**A — Docker Compose + Caddy + FrankenPHP on the existing AWS EC2 box (CHOSEN).**
Mirrors the store app's topology (edge Caddy → FrankenPHP app + queue + scheduler
containers), reuses the v1 Terraform/ephemeral wrapper, and gets "auto-update the
whole stack" for free via image rebuilds. FrankenPHP's PHP-8.4 base image also
retires the v1 PHP-version workaround. Trade-off: re-architects the runtime we
shipped yesterday; the operator installs a self-signed cert once.

**B — Keep v1 (nginx + php-fpm + systemd), add the admin UI + a TLS vhost.**
Smallest diff from what's merged. Rejected: it diverges from the store app the
operator explicitly asked to match, gives no containerized auto-patch story, and
still leaves PHP-version/PPA fragility and a hand-managed TLS setup.

**C — Rebuild on DigitalOcean + Cloudflare like JEM5 production.**
Most faithful to the store app. Rejected: discards the AWS Terraform merged an
hour ago, pulls in Cloudflare/LB/fleet machinery that a single-operator scanner
does not need, and the operator chose "reuse the AWS EC2 we just built."

## 7. Architecture

### 7.1 Compose topology (on the EC2 box, under `/opt/scanner` or `/var/www/scanner`)

```
caddy (edge)      image caddy:2        publishes 443:443 (only host port)
  - tls:    /certs/scanner.crt + /certs/scanner.key   (mounted, self-signed)
  - auth:   basic_auth {  operator  <BCRYPT_HASH from env>  }  on all routes
  - proxy:  reverse_proxy app:8000     (HTTP→HTTPS redirect; HSTS off for self-signed)
  volumes:  deploy/secrets/scanner.{crt,key}:ro, caddy-data, caddy-config

app               build: deploy/docker/app.Dockerfile  (FrankenPHP, PHP 8.4)
  - serves Laravel on :8000 (compose-internal only)
  - entrypoint: ensure /data/database.sqlite exists → migrate --force →
                config/route/view cache → exec frankenphp
  env:      APP_ENV=production, APP_DEBUG=false, APP_KEY, APP_URL=https://scanner.local,
            DB_*(sqlite /data), QUEUE/CACHE/SESSION=database, MAIL_MAILER=log
  volumes:  scanner-data:/data, scanner-storage:/app/storage/app

queue-worker      same image, entrypoint: php artisan queue:work --queue=scans,default
                  --sleep=1 --tries=1 --max-time=3600 ; volumes: scanner-data, scanner-storage

scheduler         same image, entrypoint: php artisan schedule:work
                  (runs routes/console.php: DispatchDueScansJob every minute,
                   scanner:advisory-sync daily); volumes: scanner-data, scanner-storage

volumes: scanner-data, scanner-storage, caddy-data, caddy-config
networks: default (bridge) — only caddy is published to the host
```

### 7.2 Image build (multi-stage `deploy/docker/app.Dockerfile`)

1. **assets stage** (`node:22`): `npm ci` → `npm run build` (Vite + Tailwind 4)
   → produces `public/build`. This also fixes the welcome page's `@vite` 500.
2. **vendor stage** (composer): `composer install --no-dev --optimize-autoloader`.
3. **runtime stage** (`dunglas/frankenphp:php8.4`): copy app + `vendor/` +
   `public/build`; install required PHP extensions; set `memory_limit=512M`; set
   the FrankenPHP entrypoint. No Node, no Composer in the final image. The app is
   served in **classic (non-worker) mode** (`frankenphp php-server --root
   public/` style); `laravel/octane` is not installed.

`rebuild` runs `docker compose build --pull` so every base image (frankenphp,
caddy, node) and every dependency layer is re-fetched current — the
"auto-update the whole stack" requirement. `update` rebuilds only the app image
(code changed) + runs migrations.

### 7.3 TLS & hostname

- Fixed hostname `scanner.local`. The operator adds a hosts entry mapping it to
  the box's current public IP; `deploy-scanner.sh` prints the exact line after
  `up`/`update` (the IP changes per rebuild, the hostname does not).
- Cert/key generated once via `deploy-scanner.sh cert` into `deploy/secrets/`
  (openssl self-signed, CN/SAN `scanner.local`, ~10y). Mounted into Caddy.
  Operator imports `scanner.crt` into their OS/browser trust store once; trust
  survives rebuilds because the cert is operator-held, not regenerated.
- `tunnel` verb stays as a fallback path (local port-forward to the edge or app).

### 7.4 Admin UI (Blade + Tailwind, server-rendered)

Routes (all behind the Caddy edge; no app-level auth), in `routes/web.php`:

| Method | Path | Action | Shows |
|--------|------|--------|-------|
| GET | `/` | dashboard | redirect to `/scans` (replaces welcome) |
| GET | `/scans` | `ScanController@index` | all scans, newest first; store, status, trigger, started/finished, severity counts from `summary_counts` |
| GET | `/scans/{scan}` | `ScanController@show` | findings for the scan, default sorted by `Severity::rank()` desc; filter by `?severity=` and reuse `ReportBuilder` for the rendered report section |
| GET | `/stores` | `StoreController@index` | each store + `settings` (enabled, frequency, next_due_at) + last scan |
| GET | `/stores/create` | `StoreController@create` | new-store form |
| POST | `/stores` | `StoreController@store` | create Store + StoreScanSetting (as `add-store` does today) |
| POST | `/stores/{store}/scan` | `StoreController@scan` | `ScanStoreJob::dispatch($store, 'on_demand')` → redirect to `/scans` with a flash |

- Layout: one Blade layout + a couple of components; Tailwind classes compiled in
  the assets stage. No Livewire, no Inertia, no JS framework.
- The old local-only `/preview/scan/{scan}` route is removed; its rendering
  (`ScanReportMail`/`ReportBuilder`) is reused inside `/scans/{scan}`. Because the
  site now runs `APP_ENV=production` behind edge auth, the "local-only" gate is
  replaced by the edge credential + network lockdown.
- Read-mostly: the only writes are create-store and dispatch-scan.
- **Proxy trust (builder-check decision):** Caddy terminates TLS and proxies to
  the app over internal HTTP, so `bootstrap/app.php` sets `trustProxies(at: '*')`
  and honors `X-Forwarded-Proto`/`-Host`. Without this, the POST-then-redirect
  flows (create-store, run-scan) would redirect to `http://` and secure-cookie
  sessions would not stick behind the `https://scanner.local` edge.

### 7.5 Deployment wrapper changes (`deploy-scanner.sh`, `deploy/provision.sh`)

- `provision.sh`: install **Docker Engine + compose plugin** (not PHP/nginx),
  **add ≥2 GB swap** (before any build) so the on-box image build fits in 2 GB,
  `apt-get upgrade -y` (kept), write the stack's `.env`, `docker compose up -d
  --build`. Systemd no longer runs the app; optionally a tiny unit runs `compose
  up` on boot so the box self-heals after a reboot.
- `deploy-scanner.sh` verbs:
  - `up` — terraform apply → wait for SSH → rsync repo → provision (docker +
    compose up) → print hosts line + cert-trust reminder.
  - `update` — rsync changed code → `compose build app` → `compose up -d` →
    `compose exec app php artisan migrate --force` → `optimize:clear`/cache.
  - `rebuild` — `compose down` (wipe volumes) → `compose build --pull` →
    `compose up -d` (fresh, fully patched).
  - `down` — `compose down -v` + terraform destroy (disposable).
  - `ssh`, `tunnel`, `logs` (→ `compose logs -f`), `scan` (→ `compose exec app
    php artisan scanner:scan <id>`), `add-store` (→ `compose exec` tinker/command,
    or just use the UI now).
  - `cert` — generate `deploy/secrets/scanner.{crt,key}` if absent; print trust +
    hosts instructions.
  - rsync excludes unchanged from v1 plus `node_modules`, `public/build`,
    `deploy/secrets` (secrets never leave the operator box except the cert/key
    mounted into Caddy, which are rsynced to the box's compose dir only).

### 7.6 Auth (edge basic-auth)

- Caddy `basic_auth`: username `operator` (configurable), bcrypt hash supplied by
  env `SCANNER_BASIC_AUTH_HASH`. The operator generates it with `caddy
  hash-password` (or the script wraps it); the Caddyfile interpolates the hash.
  Plaintext is never committed or rsynced.
- Rotation: set a new hash in the stack `.env`, `update`.

## 7.7 Secrets & first-run (builder-check decision)

Operator-held secrets live in a git-ignored `deploy/secrets/scanner.env` on the
operator's machine:

- `APP_KEY` — generated **once** on first `up` if absent (`php artisan
  key:generate --show` locally, or `openssl rand`), then **kept stable** across
  `update`/`rebuild` (it is not regenerated per build; sessions live at the edge,
  but a stable key keeps any app-side encryption/signing consistent).
- `SCANNER_BASIC_AUTH_USER` (default `operator`) and `SCANNER_BASIC_AUTH_HASH` —
  the hash generated once via `caddy hash-password` (the `cert`/`up` path wraps
  this) if absent.

`deploy-scanner.sh` reads `deploy/secrets/scanner.env`, generates any missing
value into it, and rsyncs it (plus `deploy/secrets/scanner.{crt,key}`) to the
box's compose directory where compose/Caddy read them. Plaintext passwords are
never committed and never printed except the one-time generated value. `update`
reuses the existing file without re-prompting.

## 8. Security posture (delta from v1)

- **New inbound**: 443, but **only from the operator /32**, same as SSH. The app,
  queue, and scheduler publish no host ports. So the attack surface added is one
  port reachable from one IP, fronted by basic-auth over TLS.
- **Self-signed cert**: encryption is real; trust is operator-installed. Residual
  risk is first-trust (operator verifies the cert fingerprint `deploy-scanner.sh
  cert` prints). Acceptable for a single-operator lab box; documented.
- **Basic-auth over TLS**: credentials are bcrypt-hashed at rest in the Caddyfile
  and sent only inside the TLS session. Not exposed to the app.
- **APP_ENV=production / APP_DEBUG=false**: no stack traces, no debug routes.
- **Secrets**: app key + basic-auth hash + cert/key live in the box's compose dir
  (rsynced from the operator's `deploy/secrets/`, git-ignored). Nothing secret is
  committed.

## 9. What's left to the builder

- Exact FrankenPHP base tag + PHP extension list (confirm against the app's
  needs: pdo_sqlite, mbstring, etc.) — latest security-supported PHP 8.4.
- The Blade layout/components markup and Tailwind styling (match a clean, plain
  admin look; no design system required).
- The entrypoint scripts (app/queue/scheduler) and healthchecks, following the
  store app's patterns (pid-1 check for the worker, HTTP `/up`-style check for
  the app if one exists).
- Whether a boot-time systemd unit runs `compose up` (self-heal on reboot) or the
  box relies on `restart: unless-stopped` + `docker` service enablement.
- Test strategy: feature tests for the admin controllers (index/show/create/
  store/scan) using the existing factories; a container smoke test that boots the
  stack, logs in through the edge with the credential, and asserts `/scans` and a
  scan detail render (the v1 container test is the template).

## 10. Relationship to the 2026-12-02 spec

The v1 spec's **infrastructure** decisions stand (AWS EC2, ephemeral public IP,
disposable data, SG locked to the operator, one-command wrapper). This doc
**replaces v1's in-VM runtime** (nginx + php-fpm + systemd app units, tunnel-only
access, APP_ENV=local, local-only preview) with the Docker + Caddy + FrankenPHP
stack, the admin website, edge TLS/auth on 443, and `APP_ENV=production`.
