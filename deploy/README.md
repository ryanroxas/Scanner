# Deploying the JROX Scanner to AWS (ephemeral, dockerized)

One command stands the scanner up on a disposable EC2 instance, one tears it down.
The box is **cattle, not a pet**: its public IP is discarded when you `down`, and
the data volume is wiped on `down` and `rebuild` by design.

The stack runs entirely in Docker: a **Caddy** edge terminates TLS and enforces
HTTP basic-auth on **443**, reverse-proxying a **FrankenPHP** app container (PHP 8.4,
classic serving) plus a queue worker and the scheduler. SQLite lives on a named
volume. Nothing but Caddy publishes a host port, and the security group only lets
your own IP reach 22 and 443.

See the design spec: `docs/superpowers/specs/2026-12-03-scanner-admin-dockerized-design.md`.

## Option A — one `terraform apply` (AWS, self-contained)

`deploy/terraform/` stands the **entire** stack up on a fresh EC2 instance in a
single `terraform apply`, with no wrapper script and nothing to pre-generate:

```
cd deploy/terraform
terraform init
terraform apply          # add -var 'operator_cidr=1.2.3.4/32' to pin your IP
```

What the apply does, end to end:
- resolves the latest Ubuntu 24.04 AMI and your public IP (for the security group);
- **generates all secrets itself** — a stable `APP_KEY`, an admin password
  (`random_password`, or pass `-var admin_password=...`), and a self-signed TLS
  cert (`tls_self_signed_cert`) whose SANs cover the instance IP/DNS and
  `scanner.local`;
- launches the instance (SSH + 443 open to your IP only, all egress);
- bundles the app source (no `vendor/`, `node_modules/`, or `public/build` — those
  are built inside the image) and uploads it with the rendered secrets over SSH;
- runs the idempotent `provision.sh`: installs Docker + swap and brings the compose
  stack up. Migrations run in the app entrypoint, so the schema (including the new
  verification / scan-profile / active-authorization tables) is applied on boot.

Then read the connection details (the password is sensitive, so ask for it):

```
terraform output url
terraform output -raw admin_password
```

Open the `url` (accept the self-signed cert once) and sign in with
`operator@scanner.local` + that password. `terraform destroy` removes everything.

> The app layer is deployment-agnostic: the same image build + entrypoint
> migrations run identically here, under Option B, and on Proxmox.

## Option B — scripted lifecycle (`deploy-scanner.sh`)

## Prerequisites (on your machine)
- `terraform`, `aws`, `ssh`, `rsync`, `curl`, `openssl`, and `docker` on PATH
  (`docker` is used locally only to hash the basic-auth password during `cert`).
- AWS credentials resolvable (`aws sts get-caller-identity` succeeds), with permission to
  run/terminate EC2 instances and manage security groups + key pairs, and to read the
  Canonical AMI SSM parameter.
- A **default VPC** in the target region (this setup does not create one).
- An SSH public key at `~/.ssh/id_ed25519.pub` (or set `SSH_KEY=...`).

## First run
```
./deploy-scanner.sh cert                    # generate operator secrets (ONE TIME, see below)
./deploy-scanner.sh up                      # create + provision (~a few minutes)
```
`cert` writes `deploy/secrets/` (git-ignored): a stable `APP_KEY` + the admin login
(`SCANNER_ADMIN_EMAIL` / `SCANNER_ADMIN_PASSWORD`) in `scanner.env`, a self-signed
cert `scanner.{crt,key}` for the fixed hostname `scanner.local`, and the rendered
`Caddyfile`. It is **idempotent** — the `APP_KEY`, admin login and cert are generated
once and never overwritten, so data signed/encrypted with the key survives a
`rebuild`. The app seeds that login on boot (`php artisan scanner:operator`) and
presents its own Laravel sign-in page; Caddy only terminates TLS. Set the admin
email/password non-interactively with `SCANNER_ADMIN_EMAIL` / `SCANNER_ADMIN_PASSWORD`,
or a strong password is generated for you.

`up` then applies Terraform, rsyncs the tree **and** `deploy/secrets/` to `/opt/scanner`
on the box, installs Docker + swap (`provision.sh`), and brings the compose stack up.
When it finishes it prints the `/etc/hosts` line to add and the browse URL.

## Reaching the site
The edge matches the host `scanner.local`, so point that name at the instance IP:
```
echo "<instance-ip> scanner.local" | sudo tee -a /etc/hosts
```
Then open `https://scanner.local` and accept the self-signed certificate once (or
import `deploy/secrets/scanner.crt` into your OS/browser trust store). Log in with the
basic-auth credential you set during `cert`. If your egress IP changes and the SG no
longer admits you, `./deploy-scanner.sh tunnel` forwards `localhost:8443 -> edge 443`
over SSH as a fallback (map `127.0.0.1 scanner.local` in hosts and open
`https://scanner.local:8443`).

## The commands
```
./deploy-scanner.sh cert                    # (re)generate / render the operator secrets
./deploy-scanner.sh up                      # create + provision (runs cert if secrets are absent)
./deploy-scanner.sh update                  # push local code, rebuild the app image, recreate
./deploy-scanner.sh rebuild                 # in-VM full rebuild: WIPE data + pull-patch base images
./deploy-scanner.sh down                    # destroy the instance, back to zero cost
./deploy-scanner.sh ssh                     # shell on the instance
./deploy-scanner.sh tunnel                  # localhost:8443 -> edge 443 (fallback access)
./deploy-scanner.sh logs                    # tail the stack logs (app, queue, scheduler, caddy)
./deploy-scanner.sh add-store <url> [name]  # create a store, enrolled in the schedule
./deploy-scanner.sh scan <store-id>         # run an on-demand scan
```

Config via env (optional): `REGION` (us-east-1), `INSTANCE_TYPE` (t3.small),
`SSH_KEY` (~/.ssh/id_ed25519.pub), `PROJECT_TAG` (jrox-scanner),
`SCANNER_SECRETS_DIR` (deploy/secrets).

## Posture (read before exposing anything)
- **`APP_ENV=production`, `APP_DEBUG=false`** in the stack. The whole UI is gated behind
  Caddy basic-auth over TLS; it enumerates a store's vulnerabilities, so it is never
  served unauthenticated.
- **Edge auth is the only auth.** The app, queue, and scheduler containers publish **no**
  host ports — Caddy on 443 is the sole ingress. The security group admits only **your
  IP** to 22 and 443. The bcrypt hash is baked into the rendered Caddyfile; the plaintext
  password is never stored or committed.
- **Self-signed TLS.** Caddy serves the operator-held `scanner.local` cert (no public CA,
  no ACME — the firewall makes an HTTP-01 challenge impossible anyway).
- **SSH host keys** go in a dedicated file (`~/.ssh/known_hosts.jrox-scanner`, override with
  `SCANNER_KNOWN_HOSTS`), not your main `known_hosts`. Verification stays on (`accept-new`);
  `up` clears the stale entry for a recycled IP so it re-learns without a mismatch.
- **Data + IP are disposable.** `down` destroys the instance (and its volume); `rebuild`
  wipes the volume in place. Do not treat this instance as a system of record.
- **Egress IP changes on every teardown**, so store WAFs cannot allowlist it — expect
  honest `host_unreachable` findings against stores that block unknown scanners.

## Updating software
- **App code** → `./deploy-scanner.sh update` (rsync + `compose build app` + recreate the
  whole stack so Caddy re-resolves the new app; migrations run in the app entrypoint).
  The data volume is preserved.
- **OS + Docker + base images** → `./deploy-scanner.sh rebuild`. Provisioning runs
  `apt-get upgrade -y` on every `up`, and `rebuild` adds `compose build --pull` to pull
  the latest FrankenPHP/Caddy base layers. `rebuild` **wipes the data volume**.
- **Vulnerability advisory data (OSV)** → automatic; the scheduler runs
  `scanner:advisory-sync` daily.

## What runs on the instance
- **Docker Engine + compose plugin** (installed by `provision.sh` from Docker's apt repo),
  plus a `/swapfile` (≥2 GB) so a `t3.small` can build the image without OOM.
- The compose stack under `/opt/scanner/deploy` (`docker compose ps` to inspect):
  - `caddy` — TLS + basic-auth edge, the only published port (`443:443`).
  - `app` — FrankenPHP serving Laravel on `:8000` (internal); runs migrations on start.
  - `queue-worker` — `queue:work --queue=scans,default`.
  - `scheduler` — `schedule:work`.
- SQLite at `/data/database.sqlite` on the `scanner-data` volume (survives `update`,
  wiped by `down`/`rebuild`).
