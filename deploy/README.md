# Deploying the JROX Scanner to AWS (ephemeral)

One command stands the scanner up on a disposable EC2 instance, one tears it down,
one rebuilds it. The box is **cattle, not a pet**: its data and public IP are
discarded on every rebuild by design.

See the design spec: `docs/superpowers/specs/2026-12-02-aws-ephemeral-deployment-design.md`.

## Prerequisites (on your machine)
- `terraform`, `aws`, `ssh`, `rsync`, `curl` on PATH.
- AWS credentials resolvable (`aws sts get-caller-identity` succeeds), with permission to
  run/terminate EC2 instances and manage security groups + key pairs, and to read the
  Canonical AMI SSM parameter.
- A **default VPC** in the target region (this setup does not create one).
- An SSH public key at `~/.ssh/id_ed25519.pub` (or set `SSH_KEY=...`).

## The commands
```
./deploy-scanner.sh up                      # create + provision (~a few minutes)
./deploy-scanner.sh update                  # push local code to the live box, no rebuild
./deploy-scanner.sh rebuild                 # destroy + recreate: fresh DB + IP, fully patched
./deploy-scanner.sh down                    # destroy everything, back to zero cost
./deploy-scanner.sh ssh                     # shell on the instance
./deploy-scanner.sh tunnel                  # localhost:8080 -> instance:80 (view reports)
./deploy-scanner.sh add-store <url> [name]  # create a store, enrolled in the schedule
./deploy-scanner.sh scan <store-id>         # run an on-demand scan
./deploy-scanner.sh logs                    # tail queue + scheduler journals
```

Config via env (optional): `REGION` (us-east-1), `INSTANCE_TYPE` (t3.small),
`SSH_KEY` (~/.ssh/id_ed25519.pub), `PROJECT_TAG` (jrox-scanner).

## Posture (read before exposing anything)
- **`APP_ENV=local`, `APP_DEBUG=false`.** The `/preview` report page is intentionally
  gated to the `local` env; it enumerates a store's vulnerabilities, so it is **never**
  exposed over public HTTP.
- **No inbound HTTP.** The security group allows SSH **from your IP only**. nginx binds
  to `127.0.0.1`. View reports through `./deploy-scanner.sh tunnel`, not a public port.
- **SSH host keys** go in a dedicated file (`~/.ssh/known_hosts.jrox-scanner`, override with
  `SCANNER_KNOWN_HOSTS`), not your main `known_hosts`. Verification stays on (`accept-new`);
  `up`/`rebuild` clears the stale entry for a recycled IP so it re-learns without a mismatch.
- **Data + IP are disposable.** `down`/`rebuild` destroy the SQLite database and release
  the public IP. Do not treat this instance as a system of record.
- **Egress IP changes on every rebuild**, so store WAFs cannot allowlist it — expect
  honest `host_unreachable` findings against stores that block unknown scanners.

## Updating software
- **App code** → `./deploy-scanner.sh update` (rsync + migrate + restart workers).
- **OS / PHP / nginx patches** → `./deploy-scanner.sh rebuild`. Provisioning runs
  `apt-get upgrade -y` on every `up`/`rebuild`, so a rebuilt box is fully patched. You
  *can* also `ssh` in and `sudo apt upgrade`, but that makes the box drift from its
  definition; rebuilding is the intended path.
- **Vulnerability advisory data (OSV)** → automatic; the scheduler runs
  `scanner:advisory-sync` daily (and once at provision time).

## What runs on the instance
- nginx + php-fpm (PHP 8.4 via the `ondrej/php` PPA — the app's `composer.lock` requires
  `php>=8.4.1`), serving Laravel on `127.0.0.1`.
- `scanner-queue.service` — the queue worker.
- `scanner-schedule.timer` — fires `php artisan schedule:run` every minute.
- SQLite at `/var/www/scanner/database/database.sqlite`.
All app processes run as `www-data`.
