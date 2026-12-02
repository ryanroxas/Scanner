# AWS Ephemeral Scanner Deployment — Design

> **Status:** brainstormed 2026-12-02, builder-check passed, awaiting approval. Not yet built.
> Operational-infrastructure spec: adds a deploy layer around the existing app;
> changes no application code. Builder-check resolutions folded in inline and
> listed in §10.

## 1. Intent & Why

Stand up the scanner on AWS with a **single command**, tear it down with a single
command, and rebuild it the same way — so a working instance is disposable
infrastructure, not a hand-built pet. The target use is a **lab / demo / test**
environment: spin it up to exercise or show the scanner, destroy it to stop all
cost, rebuild from scratch when needed.

Driven by `deploy-scanner.sh up | down | rebuild`, wrapping Terraform. Everything
AWS creates is owned by Terraform state so `destroy` leaves nothing behind.

## 2. Goals / Non-Goals / Anti-Goals

**Goals**
- One command up, one command down, one command rebuild — no manual AWS console steps.
- A fast local **edit loop**: one `update` command rsyncs code to the live box and
  restarts the workers, no rebuild. (No CI/CD; deploys run from the operator's machine —
  see §3. Push-to-deploy was considered and declined as it fights the ephemeral posture.)
- A fully provisioned, self-running scanner: nginx + php-fpm + SQLite, with the queue
  worker and scheduler running under systemd so scheduled scans and advisory sync fire
  on their own.
- `destroy` returns the account to zero scanner resources and near-zero cost.
- Useful out of the box: a seeded advisory cache and a one-command way to add a target
  store and run a scan.

**Non-Goals**
- Production hardening, HA, autoscaling, multi-AZ. One instance, one AZ.
- A persistent system of record. Scan history is deliberately disposable (§3).
- An admin UI or the Phase 8 control-plane API (unbuilt; targets are added via CLI).
- Multi-operator / shared state (local Terraform state; §5.5 notes the S3 upgrade).

**Anti-Goals** (these would mean we built the wrong thing)
- Anything that survives `destroy` and silently accrues cost (stray EBS volumes, EIPs,
  NAT gateways, snapshots).
- Treating this instance as durable storage and losing data on an expected rebuild.
- Scanning store **origins** instead of their public edge — the master design calls
  vantage point a correctness constraint, not a preference.

## 3. Key Decisions (from brainstorming, 2026-12-02)

| Decision | Choice | Why |
|---|---|---|
| Cloud / compute | AWS, single **EC2** instance (t3.small, Ubuntu 24.04 LTS) | Matches the existing single-box, SQLite, systemd design. No translation layer. |
| Data on teardown | **Disposable** — SQLite lives on the instance's root volume and dies with it | User chose a lab posture. No EBS/snapshot/RDS, nothing to leave behind. |
| Egress IP | **Ephemeral** — fresh public IP each rebuild, no Elastic IP | Lab posture; not allowlisted by store WAFs. Keeps cost at zero and resources clean. |
| Orchestration | **Terraform** for all AWS resources; **cloud-init** for in-VM provisioning | Terraform owns lifecycle (clean destroy); config-mgmt work stays in cloud-init. |
| State | **Local** Terraform state file beside the script | Single operator, single machine. S3 backend is a documented upgrade (§5.5). |
| Code delivery | **`rsync`** the working tree to the instance after boot | Picks up uncommitted changes; no GitHub deploy key on the box; tree is ~1.8 MB. |
| Inbound access | SSH **from the operator's current public IP only**; **no inbound HTTP** | `/preview` enumerates a store's vulnerabilities and must stay unreachable. |
| Report viewing | Over an **SSH tunnel** to the instance's local web server | Honors "never reachable where it could be reached" without opening a port. |
| App env | **`APP_ENV=local`, `APP_DEBUG=false`** | `/preview` is hard-gated to the `local` env and the route can't be edited (§5); `local` makes the tunnel deliverable actually work, while `APP_DEBUG=false` keeps stack traces unexposed. |
| Target ingestion | `deploy-scanner.sh add-store <url>` via `artisan tinker`, **enrolled in scheduling** | No ingress API exists yet (Phase 8 unbuilt); needs no new application code. Sets `enabled`, `frequency`, and `next_due_at=now()` so the scheduler actually picks it up (the migration default is null → otherwise never scanned). |
| App/worker user | Everything app-side runs as **`www-data`** | php-fpm, `queue:work`, and `schedule:run` must share one identity so all three read/write the single SQLite file and `storage/`. |
| Network | **Default VPC** + one security group | Exists in every account/region; nothing to create or tear down. |

## 4. Architecture

```
operator machine (AWS creds + terraform + this repo)
   │  deploy-scanner.sh up|down|rebuild|ssh|scan|add-store|logs
   ▼
Terraform (local state)
   ├─ data: default VPC/subnet, latest Ubuntu 24.04 AMI (via SSM public parameter)
   ├─ aws_key_pair            (operator's SSH public key)
   ├─ aws_security_group      (ingress: SSH from operator IP; egress: all)
   └─ aws_instance (t3.small, Ubuntu 24.04)
          user_data = cloud-init  ─┐
                                   ▼
        in-VM provisioning (cloud-init + provision.sh rsync'd up)
          • apt: php8.3-{cli,fpm,mbstring,xml,curl,sqlite3,zip,bcmath,intl},
                 composer, nginx, git, rsync
          • app: composer install; .env; key:generate; migrate; (optional vite build)
          • systemd: scanner-queue.service      (php artisan queue:work --queue=scans,default)
                     scanner-schedule.timer      (php artisan schedule:run, every minute)
          • nginx + php-fpm serving 127.0.0.1 (no public HTTP)
          • one-time: php artisan scanner:advisory-sync
                                   │ public internet (egress)
                                   ▼
                    store edges  +  OSV (osv-vulnerabilities.storage.googleapis.com)
```

**Lifecycle:** `up` = `terraform apply` then rsync code + run provisioning.
`down` = `terraform destroy` (instance + SG + key pair gone; root volume deleted; no
residue). `rebuild` = `down` then `up` — a brand-new instance and empty database.

## 5. Components (what gets built)

All new files live under a new top-level **`deploy/`** directory; **no file under
`app/`, `config/`, `routes/`, or `database/` is modified.**

### 5.1 `deploy/terraform/`
- `main.tf` — provider, data sources (default VPC/subnets, Ubuntu AMI via
  `/aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id`
  SSM parameter), `aws_key_pair`, `aws_security_group`, `aws_instance` with
  `user_data`. Root volume `delete_on_termination = true`.
- `variables.tf` — `region` (default `us-east-1`), `instance_type` (default `t3.small`),
  `ssh_public_key_path` (default `~/.ssh/id_ed25519.pub`), `operator_cidr`
  (default: auto-detected `<my-ip>/32`), `project_tag`.
- `outputs.tf` — `public_ip`, `public_dns`, `ssh_command`.
- `cloud-init.yaml.tftpl` — minimal: install rsync/git, create the app user and app
  dir, drop a marker the script waits on. Heavy lifting is in `provision.sh` (rsync'd
  up) so provisioning can be re-run without a rebuild.

### 5.2 `deploy/provision.sh`
Idempotent in-VM setup, run as root: apt installs, `composer install --no-dev
--optimize-autoloader`, write `.env` (from `deploy/env.scanner.tmpl` — sets
`APP_ENV=local`, `APP_DEBUG=false`), `key:generate`, `touch` the SQLite file,
`migrate --force`, create the app dir under `/var/www/scanner` owned by
`www-data:www-data`, `chown -R www-data` the tree and raise the CLI `memory_limit`
(512M), install the systemd units, then a **best-effort** `advisory-sync` (`|| true`,
logged) so a slow/large OSV fetch can't fail the build — the daily scheduled run
retries it. Safe to re-run.

**rsync/ownership model:** the tree is rsync'd as the `ubuntu` login user into a
staging path; `provision.sh` moves it into `/var/www/scanner` and chowns to `www-data`.
This keeps the one SQLite DB writable by the worker and php-fpm alike.

### 5.3 `deploy/systemd/`
- `scanner-queue.service` — `php artisan queue:work --queue=scans,default --sleep=3 --tries=1 --timeout=600`, `Restart=always`.
- `scanner-schedule.service` + `scanner-schedule.timer` — `OnCalendar=*:0/1`, runs
  `php artisan schedule:run`. (systemd timer rather than crontab, so it's version-controlled.)
- Both units run as **`User=www-data`** — the same identity as php-fpm — so worker,
  scheduler, and web all share the SQLite DB and `storage/` without permission gaps.

### 5.4 `deploy/nginx/scanner.conf`
Server block on `127.0.0.1:80` → php-fpm. Bound to localhost; reached only via SSH tunnel.

### 5.5 `deploy-scanner.sh` (repo root)
Thin, well-signposted wrapper. Verbs:
- `up` — preflight (terraform installed, AWS creds valid via `sts get-caller-identity`,
  a **default VPC exists** in the region, SSH key present), `terraform apply`, wait for
  SSH, `rsync` the tree (excluding `.git`, `vendor`, `node_modules`,
  `deploy/terraform/.terraform`), run `provision.sh`, print the ready URL/tunnel hint.
  Re-running `up` on a live instance re-applies the security group with the operator's
  **current** public IP, so a changed IP is fixed without a rebuild.
- `update` — the edit loop: `rsync` the current tree to the **live** instance (same
  exclusions as `up`), then re-run only the cheap steps — `composer install` if
  `composer.lock` changed, `migrate --force`, clear caches, and **restart** the
  `scanner-queue` and `scanner-schedule` units so the long-running PHP processes load the
  new code. No `terraform apply`, no rebuild, DB untouched beyond migrations. If
  `terraform plan` shows infra drift (instance/SG/region changed), `update` stops and tells
  the operator to run `up` instead — code-push never silently reshapes infrastructure.
- `down` — `terraform destroy`.
- `rebuild` — `down` then `up`.
- `ssh` — open a shell on the instance.
- `tunnel` — forward `localhost:8080` → instance:80 for viewing `/preview`.
- `add-store <url> [name]` — `artisan tinker` one-liner inserting a `Store` +
  `StoreScanSetting` with `enabled=true`, `frequency=weekly`, `next_due_at=now()` so the
  scheduler enrolls it on the next tick; prints the new store id.
- `scan <store-id>` — `php artisan scanner:scan <id>`.
- `logs` — tail the queue/scheduler journals.
- Local state note + an S3-backend stub (commented) for the multi-machine upgrade.

## 6. Constraints

- **Vantage point:** EC2 reaches store edges over the public internet — satisfies the
  correctness constraint by default. The provisioning must not add `/etc/hosts` pins or
  internal shortcuts.
- **Ephemeral IP accepted:** this instance is **not** allowlistable; store WAFs may
  throttle/block it, surfacing honest `host_unreachable` findings. Documented, not a bug.
- **Disposable data accepted:** never promote this instance to a system of record; a
  rebuild is total data loss by design.
- **Secrets:** `APP_KEY` generated fresh per build (never committed). AWS creds come from
  the operator's environment, never written to the repo or the instance. SSH ingress is
  locked to the operator's `/32`.
- **IAM scope (operator identity):** EC2 run/describe/terminate instances, create/delete
  security groups and key pairs, describe VPCs/subnets, and `ssm:GetParameter` on the
  public Canonical AMI path. No persistent IAM is created on AWS; the instance runs with
  no instance profile (it needs no AWS API access).
- **Default VPC assumed present.** If the region has none (deleted, or blocked by an SCP),
  `up` fails fast in preflight with a clear message rather than creating a VPC — building
  one would reopen the "clean destroy / zero residue" anti-goal. Creating a minimal VPC is
  a documented future option, not this phase.
- **No Phase 8 API:** targets enter only via `add-store` / seeding. A deploy with no
  stores scans nothing — expected.
- **Dependency checks need lockfiles** at `SCANNER_MANIFEST_PATH/{store_id}/`; absent
  them the SBOM/advisory checks cleanly no-op. Staging lockfiles is out of scope here;
  `add-store` sets up the store row only.
- **Cost:** t3.small + gp3 root only; `destroy` → ~\$0. No NAT gateway (default VPC public
  subnet + public IP), no EIP, no RDS.
- **Advisory-sync sizing:** the OSV npm set is large and parsed in PHP. On a 2 GB t3.small
  the one-time seed is best-effort (`|| true`) with `memory_limit=512M`; if it proves too
  heavy, bump `instance_type` (already a variable) — it does not change the design.
- **Operator IP churn:** `operator_cidr` is auto-detected at `up`/rebuild. If the
  operator's public IP changes mid-session, re-run `up` to re-apply the SG (no rebuild).

## 7. Approaches Considered

1. **EC2 + Terraform + cloud-init + wrapper script — CHOSEN.** One instance maps 1:1 to
   the app's single-box/SQLite/systemd design; Terraform gives a clean one-command
   up/down/rebuild and a provably empty account after `destroy`.
2. **ECS/Fargate (containers).** Rejected: SQLite on a local file and long-lived
   `queue:work`/scheduler processes don't fit stateless containers; needs a task def,
   execution/task roles, log groups, and a load balancer or exec setup — far more to
   build and tear down for a lab, with no payoff.
3. **Elastic Beanstalk.** Rejected: opinionated platform that hides the systemd/queue/
   scheduler wiring we specifically need to control, slower rebuilds, and messier to
   destroy to truly zero.
4. **Lightsail.** Rejected: simpler VPS story but a weaker Terraform/provider surface and
   less control over the security group and egress than the default-VPC EC2 path, which
   is already this simple.

## 8. What's Left to the Builder

- Resolve the Ubuntu 24.04 AMI per region via the Canonical SSM public parameter (don't
  hardcode an AMI id). **PHP 8.4 is required and comes from the `ondrej/php` PPA** —
  *corrected during build: composer.lock pins Symfony 8.1 (`php>=8.4.1`), so stock 8.3
  cannot run the app. The "8.3, no PPA" assumption here was wrong (see ledger Task 2 ruling).*
- nginx server block + php-fpm socket path for Ubuntu 24.04: `php8.4-fpm.sock`.
- Decide whether to run `npm ci && npm run build` on the box: needed only so the
  `welcome`/`/preview` pages render (`@vite`). **Builder's call:** include it (keeps
  `/preview` working over the tunnel) unless it materially slows provisioning; the scan
  pipeline itself never touches Vite.
- Script ergonomics: arg parsing, clear preflight errors (terraform missing, no AWS
  creds, no SSH key), idempotent re-runs, and a short `README` in `deploy/`.
- Tag every AWS resource with `project_tag` so a stray resource is easy to spot.

## 9. References
- Master design — `docs/superpowers/specs/2026-07-11-ecommerce-security-scanner-design.md`
- Control-plane API (vantage point, egress IP rationale) — `2026-07-15-scanner-control-plane-api-design.md`
- Ops notes (queue/scheduler runtime) — `docs/scanner-ops.md`
- Terraform AWS provider — https://registry.terraform.io/providers/hashicorp/aws/latest/docs
- Ubuntu AMI SSM parameters — https://ubuntu.com/server/docs/cloud-images/amazon-ec2

## 10. Builder-Check Resolutions (2026-12-02)

A fresh builder read this doc and raised four load-bearing questions. All resolved as
author calls (no open questions remain); folded inline above.

1. **`/preview` vs `APP_ENV`.** The route hard-gates `/preview` to `local` and §5 forbids
   editing it. Run **`APP_ENV=local` with `APP_DEBUG=false`** so the report tunnel works
   without exposing stack traces; env template renamed `env.scanner.tmpl`. (§3, §5.2)
2. **`add-store` and the scheduler.** `next_due_at` defaults to null, so a naive store is
   never auto-scanned. `add-store` now sets `enabled`, `frequency=weekly`,
   `next_due_at=now()` — making the "scheduled scans fire on their own" goal true. (§3, §5.5)
3. **Ownership / SQLite writability.** App dir `/var/www/scanner` owned by `www-data`;
   worker and scheduler units run as `www-data` too, so all three processes share the one
   DB and `storage/`. rsync lands as `ubuntu`, then `provision.sh` relocates + chowns. (§5.2, §5.3)
4. **Default VPC + IAM.** Default VPC is assumed but preflight fails fast with a clear
   message if absent (no auto-created VPC). Required operator IAM scope documented. (§5.5, §6)

Lower-risk notes also folded in: operator-IP churn (re-run `up`, no rebuild) and
advisory-sync sizing on a 2 GB box (best-effort seed; bump `instance_type` if needed).
