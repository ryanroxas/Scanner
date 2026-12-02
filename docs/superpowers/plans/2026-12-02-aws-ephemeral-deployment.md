# AWS Ephemeral Scanner Deployment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A single `deploy-scanner.sh` that stands up, updates, rebuilds, and tears down the scanner on a disposable AWS EC2 instance with one command each.

**Architecture:** Terraform owns all AWS resources (one t3.small Ubuntu 24.04 instance in the default VPC, a security group, a key pair) so `destroy` leaves zero residue. cloud-init + an rsync'd `provision.sh` install nginx + php-fpm + SQLite and register systemd units for the queue worker and scheduler. A thin bash wrapper drives Terraform and the rsync-based code push.

**Tech Stack:** Terraform (hashicorp/aws provider), AWS EC2, Ubuntu 24.04 LTS, PHP 8.3 (Ubuntu repos), nginx, php-fpm, systemd, bash, SQLite. App is Laravel 13 (unchanged).

**Spec:** `docs/superpowers/specs/2026-12-02-aws-ephemeral-deployment-design.md`

**Verification note (infra, not unit-testable):** HCL is verified with `terraform fmt -check` + `terraform validate`; bash with `bash -n` + `shellcheck`; systemd units with `systemd-analyze verify`. Provisioning behavior is proven in a local Docker Ubuntu 24.04 container where practical, and end-to-end against real AWS in Task 4 (which incurs cost and needs the §Prerequisites met). "Write the failing test" below means "write the check and watch it fail for the stated reason."

## Prerequisites (operator environment, confirm before Task 4)
- AWS credentials resolvable in the shell (`aws sts get-caller-identity` succeeds).
- A **default VPC exists** in the target region.
- IAM scope: EC2 run/describe/terminate, SG + key-pair create/delete, describe VPC/subnet, `ssm:GetParameter` on the Canonical AMI path.
- `terraform`, `aws`, `ssh`, `rsync`, `shellcheck` installed locally; an SSH keypair at `~/.ssh/id_ed25519.pub` (or override).

## Global Constraints
- **App code is frozen:** no new or changed file under `app/`, `config/`, `routes/`, `database/`. All new files live under `deploy/`, plus `deploy-scanner.sh` at repo root.
- Ubuntu **24.04 LTS**. **PHP 8.4 via the `ondrej/php` PPA** — *corrected during execution (see ledger Task 2 ruling): the committed `composer.lock` pins Symfony 8.1 (`php>=8.4.1`), so Ubuntu 24.04's stock PHP 8.3 cannot run the app. Inline `php8.3-*`/`php8.3-fpm.sock` mentions below predate this and read as 8.4 in the shipped `deploy/`.*
- `.env` on the instance sets **`APP_ENV=local`** and **`APP_DEBUG=false`**.
- Instance type default **`t3.small`**; region variable default **`us-east-1`**.
- **Fully ephemeral:** root volume `delete_on_termination = true`; **no** Elastic IP, EBS data volume, RDS, or NAT gateway.
- Everything app-side (php-fpm, `queue:work`, `schedule:run`) runs as **`www-data`**.
- SSH ingress locked to the operator's **`/32`**; **no inbound HTTP**.
- **Terraform owns every AWS resource**; `destroy` leaves zero residue. No instance profile; no AWS creds written to the repo or instance.
- `scanner:advisory-sync` at provision time is **best-effort** (`|| true`, logged).
- App directory on the instance: **`/var/www/scanner`**.

## Review Focus
- **SQLite / storage writability by `www-data`:** if the DB file or `storage/` isn't writable by the worker *and* php-fpm, the first scan fails to persist silently. → pinned in Task 2 (scan as `www-data` writes a finding).
- **Stale code after `update`:** `queue:work` is a long-running PHP process; if `update` doesn't restart the units, new code never loads. → pinned in Task 3 (`update` restarts both units).
- **`destroy` residue:** a leaked key pair, SG, or volume costs money or blocks the next `up`. → pinned in Task 4 (post-`down`, `terraform state list` empty).
- **`/preview` returns 404:** the route is gated to `APP_ENV=local`; a wrong env silently kills the report tunnel. → pinned in Task 2 (`/preview/scan/{id}` returns 200, not 404).
- **Store added but never scheduled:** `next_due_at` defaults to null, so a naive `add-store` is never picked up by `DispatchDueScansJob`. → pinned in Task 3 (`add-store` sets `next_due_at`).

---

### Task 1: Terraform infrastructure

**Files:**
- Create: `deploy/terraform/main.tf`
- Create: `deploy/terraform/variables.tf`
- Create: `deploy/terraform/outputs.tf`
- Create: `deploy/terraform/cloud-init.yaml.tftpl`

**Interfaces:**
- Consumes: operator AWS creds (env); `var.ssh_public_key_path`, `var.region`, `var.instance_type`, `var.operator_cidr`, `var.project_tag`.
- Produces: outputs `public_ip` (string), `public_dns` (string), `ssh_command` (string). Instance tagged `Project = var.project_tag`. SSH user is `ubuntu`. These names are consumed by `deploy-scanner.sh` in Task 3.

- [ ] **Step 1: Write `variables.tf`** — declare `region` (default `"us-east-1"`), `instance_type` (default `"t3.small"`), `ssh_public_key_path` (default `"~/.ssh/id_ed25519.pub"`), `operator_cidr` (string, no default — supplied by the script), `project_tag` (default `"jrox-scanner"`).

- [ ] **Step 2: Write `main.tf`** — `provider "aws"` keyed on `var.region`; data sources for the default VPC (`aws_vpc { default = true }`), its subnets, and the Ubuntu 24.04 AMI via SSM parameter `/aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id`; `aws_key_pair` from `file(var.ssh_public_key_path)`; `aws_security_group` (ingress tcp/22 from `[var.operator_cidr]`, egress all); `aws_instance` (type `var.instance_type`, the AMI, a default subnet, the SG, the key pair, `associate_public_ip_address = true`, `root_block_device { delete_on_termination = true }`, `user_data = templatefile("cloud-init.yaml.tftpl", {...})`, tag `Project`). Write `outputs.tf`.

- [ ] **Step 3: Write `cloud-init.yaml.tftpl`** — minimal `#cloud-config`: `package_update: true`, install `rsync` and `git`, create `/var/www/scanner` owned by `www-data`, and `write_files` a readiness marker script. Heavy lifting stays in `provision.sh` (Task 2).

- [ ] **Step 4: Verify — fmt + validate fail then pass**

Run: `cd deploy/terraform && terraform fmt -check && terraform init -backend=false && terraform validate`
Expected first run: FAIL (unformatted or undeclared reference). Fix, then: PASS (`Success! The configuration is valid.`).

- [ ] **Step 5: Commit**

```bash
git add deploy/terraform
git commit -m "feat(deploy): terraform infra for ephemeral scanner instance"
```

---

### Task 2: In-VM provisioning (script, env, systemd units, nginx)

**Files:**
- Create: `deploy/provision.sh`
- Create: `deploy/env.scanner.tmpl`
- Create: `deploy/systemd/scanner-queue.service`
- Create: `deploy/systemd/scanner-schedule.service`
- Create: `deploy/systemd/scanner-schedule.timer`
- Create: `deploy/nginx/scanner.conf`

**Interfaces:**
- Consumes: the rsync'd app tree at `/var/www/scanner` (owned `www-data` after Step).
- Produces: `provision.sh` is idempotent and run as root with no arguments. After it completes, `systemctl is-active scanner-queue` and `php-fpm` are active, and `sudo -u www-data php artisan scanner:scan <id>` persists findings. Consumed by `deploy-scanner.sh` (`up`, `update`).

- [ ] **Step 1: Write the systemd units + nginx conf**
  - `scanner-queue.service`: `User=www-data`, `WorkingDirectory=/var/www/scanner`, `ExecStart=/usr/bin/php artisan queue:work --queue=scans,default --sleep=3 --tries=1 --timeout=600`, `Restart=always`.
  - `scanner-schedule.service`: `Type=oneshot`, `User=www-data`, `ExecStart=/usr/bin/php artisan schedule:run`.
  - `scanner-schedule.timer`: `OnCalendar=*:0/1`, `Persistent=false`, `[Install] WantedBy=timers.target`.
  - `nginx/scanner.conf`: server on `127.0.0.1:80`, root `/var/www/scanner/public`, PHP via `fastcgi_pass unix:/run/php/php8.3-fpm.sock`.

- [ ] **Step 2: Write `env.scanner.tmpl`** — `APP_ENV=local`, `APP_DEBUG=false`, `APP_KEY=` (filled by `key:generate`), `DB_CONNECTION=sqlite`, `DB_DATABASE=/var/www/scanner/database/database.sqlite`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `MAIL_MAILER=log`, scanner defaults left to `config/scanner.php`.

- [ ] **Step 3: Write `provision.sh`** — `set -euo pipefail`; `apt-get install -y` `php8.3-cli php8.3-fpm php8.3-mbstring php8.3-xml php8.3-curl php8.3-sqlite3 php8.3-zip php8.3-bcmath php8.3-intl composer nginx`; set CLI `memory_limit=512M`; `composer install --no-dev --optimize-autoloader`; copy `.env` from the template if absent; `php artisan key:generate --force`; `touch database/database.sqlite`; `chown -R www-data:www-data /var/www/scanner`; `sudo -u www-data php artisan migrate --force`; install + `systemctl enable --now` the units and nginx; link `scanner.conf`; `sudo -u www-data php artisan scanner:advisory-sync || true`. Idempotent (guard re-runs).

- [ ] **Step 4: Write the failing checks** — `bash -n deploy/provision.sh`; `shellcheck deploy/provision.sh`; `systemd-analyze verify deploy/systemd/scanner-queue.service deploy/systemd/scanner-schedule.service`.
Expected first run: FAIL (syntax / shellcheck findings / unit lint). 

- [ ] **Step 5: Containerized provision proof (no AWS)** — in `docker run --rm -v "$PWD":/src ubuntu:24.04`, copy `/src` to `/var/www/scanner`, run the apt + composer + migrate portion of `provision.sh` (skip `systemctl`, unavailable in a plain container), then:
  - seed one store via tinker (`Store::create(...)->settings()->create([...])`), then `sudo -u www-data php artisan scanner:scan <id>` → asserts a finding row persists. The target can be unreachable: `ScanRunner` still persists a `host_unreachable` finding, which proves the DB and `storage/` are writable by `www-data` without needing live network egress from the container.
  - under `APP_ENV=local`, a request to `/preview/scan/<id>` returns **200**, not 404 (proves the env gate).

- [ ] **Step 6: Run checks to verify they pass** — all of Step 4 clean; Step 5 scan persists ≥1 finding and `/preview` returns 200.

- [ ] **Step 7: Commit**

```bash
git add deploy/provision.sh deploy/env.scanner.tmpl deploy/systemd deploy/nginx
git commit -m "feat(deploy): in-VM provisioning, systemd units, nginx, env template"
```

---

### Task 3: `deploy-scanner.sh` wrapper + README

**Files:**
- Create: `deploy-scanner.sh` (repo root, executable)
- Create: `deploy/README.md`

**Interfaces:**
- Consumes: Task 1 outputs (`public_ip`, `ssh_command`), Task 2 `provision.sh`.
- Produces: verbs `up | update | rebuild | down | ssh | tunnel | add-store | scan | logs`; `operator_cidr` auto-detected as `<curl ifconfig.me>/32` and passed to Terraform.

- [ ] **Step 1: Write the failing checks** — `bash -n deploy-scanner.sh`; `shellcheck deploy-scanner.sh`; `./deploy-scanner.sh` with no verb prints usage and exits non-zero; `./deploy-scanner.sh up` with AWS creds unset exits with a clear "AWS credentials not found" message (not a raw Terraform stack trace).
Expected first run: FAIL (file absent).

- [ ] **Step 2: Implement the script.** Structure: `preflight()` (checks `terraform`/`aws`/`ssh`/`rsync` present, `aws sts get-caller-identity`, and that a default VPC exists); a `tf()` helper running Terraform in `deploy/terraform`; `rsync_tree()` excluding `.git vendor node_modules deploy/terraform/.terraform`. Verbs:
  - `up`: preflight → `tf apply -auto-approve -var operator_cidr=... -var ...` → wait for SSH → `rsync_tree` → `ssh sudo bash /var/www/scanner/deploy/provision.sh` → print URL + tunnel hint.
  - `update`: require instance exists; `terraform plan -detailed-exitcode` — if it reports infra drift, abort with "run `up`, not `update`"; else `rsync_tree` → ssh run the cheap steps (`composer install` if `composer.lock` changed, `migrate --force`, cache clear, `systemctl restart scanner-queue scanner-schedule.timer`).
  - `rebuild`: `down` then `up`. `down`: `tf destroy -auto-approve`.
  - `ssh`: exec the `ssh_command` output. `tunnel`: `ssh -L 8080:127.0.0.1:80`. `logs`: `journalctl -u scanner-queue -u scanner-schedule -f` over ssh.
  - `add-store <url> [name]`: ssh `php artisan tinker --execute` running `$s=App\Models\Store::create(['name'=>$name,'primary_url'=>$url]); $s->settings()->create(['enabled'=>true,'frequency'=>'weekly','next_due_at'=>now()]); echo $s->id;` → print the id.
  - `scan <id>`: ssh `php artisan scanner:scan <id>`.

- [ ] **Step 3: Write `deploy/README.md`** — the four-verb model, prerequisites, the `APP_ENV=local`/no-public-HTTP posture, `tunnel` usage, and the "data + IP are disposable" warning.

- [ ] **Step 4: Verify checks pass** — Step 1 checks clean; `add-store`'s tinker string sets `next_due_at` (assert via a local sqlite + tinker dry-run: the created setting row has non-null `next_due_at`); a simulated infra-drift `plan` makes `update` abort with the correct message (stub `terraform` on PATH returning exit 2).

- [ ] **Step 5: Commit**

```bash
git add deploy-scanner.sh deploy/README.md
git commit -m "feat(deploy): deploy-scanner.sh wrapper (up/update/rebuild/down/...) + README"
```

---

### Task 4: End-to-end AWS acceptance

**Files:** none (exercises the real system). Records results in `docs/scanner-ops.md` under a new "AWS ephemeral deploy" note.

**Interfaces:** Consumes everything above. Produces a documented, repeatable acceptance run. **Incurs AWS cost; requires §Prerequisites.**

- [ ] **Step 1: `./deploy-scanner.sh up`** → Expected: completes; prints a public IP; `./deploy-scanner.sh ssh` lands a shell.
- [ ] **Step 2: Service health** → over ssh: `systemctl is-active scanner-queue php8.3-fpm nginx` all `active`; `systemctl list-timers` shows `scanner-schedule.timer`.
- [ ] **Step 3: Functional scan** → `./deploy-scanner.sh add-store https://example.com` prints an id; `./deploy-scanner.sh scan <id>` reports a completed scan with ≥1 finding row.
- [ ] **Step 4: Report tunnel** → `./deploy-scanner.sh tunnel` then `curl -s localhost:8080/preview/scan/1` returns HTML (HTTP 200), proving `APP_ENV=local`.
- [ ] **Step 5: `update` loop** → touch a Blade/view line locally, `./deploy-scanner.sh update`; Expected: no rebuild, instance IP unchanged, the change is live, both units show a fresh restart (`systemctl show -p ActiveEnterTimestamp`).
- [ ] **Step 6: `./deploy-scanner.sh down`** → Expected: `terraform state list` (in `deploy/terraform`) is empty; `aws ec2 describe-instances --filters Name=tag:Project,Values=jrox-scanner` shows none running; no leftover key pair or SG with the project tag.
- [ ] **Step 7: Record** the run (region, instance type, timings, cost note) in `docs/scanner-ops.md`; commit.

```bash
git add docs/scanner-ops.md
git commit -m "docs(deploy): record AWS ephemeral deploy acceptance run"
```
