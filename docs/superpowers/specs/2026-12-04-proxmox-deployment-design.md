# Proxmox + Terraform deployment option — design

**Status:** draft for approval
**Date:** 2026-12-04
**Builds on:** `docs/superpowers/specs/2026-12-03-scanner-admin-dockerized-design.md` (the dockerized stack this reuses verbatim).

## Intent / why

The JROX Scanner already deploys to a disposable AWS EC2 box. The operator wants a
second, equivalent target: a VM on their **local Proxmox** host, provisioned with
Terraform, running the **same dockerized stack**. Motivation is self-hosting on
the homelab instead of paying for (and depending on) AWS. AWS stays as-is; the
operator chooses the target per run.

## Goals

- `TARGET=proxmox ./deploy-scanner.sh up` creates a Proxmox VM and brings up the
  identical stack (Caddy TLS + basic-auth on 443 → FrankenPHP app + queue worker +
  scheduler, SQLite on a volume), reachable at `https://scanner.local`.
- Everything above the VM is **shared, unchanged**: `deploy/docker-compose.yml`,
  `deploy/docker/`, `provision.sh` (Docker + swap + `compose up`), and the
  `cert`/secrets flow.
- The AWS path keeps working exactly as today; `TARGET` defaults to `aws`.
- The VM gets a **fixed static IP `192.168.0.169/24`** on the LAN.
- In-VM **ufw** allows only **22 and 443** (default-deny incoming otherwise).

## Non-goals / anti-goals

- No HA, no clustering, no multiple VMs — one disposable VM, mirroring the AWS box.
- No change to the app, the admin UI, the compose stack, or the cert flow.
- No per-source-IP firewalling (open 22+443 to the whole LAN, per operator choice).
  (Note: Docker publishes 443 via its own iptables rules that **bypass ufw**, so ufw
  governs host services like SSH; the container's 443 is reachable regardless. This
  matches the "open 22+443" intent; it is not a mechanism to *restrict* 443.)
- No public exposure / ACME — self-signed cert for `scanner.local`, same as AWS.
- `deploy/terraform/` (AWS) and the Proxmox module do **not** share Terraform code;
  they are independent root modules (different providers).

## Constraints

- **Provider:** `bpg/proxmox` (Terraform registry), token auth.
- **Proxmox facts (operator-supplied):** node `Px`; VM disk datastore `lvm`;
  image/cloud-init datastore `local`; bridge `vmbr0`; gateway `192.168.0.1`;
  DNS `8.8.8.8`; static IP `192.168.0.169/24`.
- **Credentials:** `keys.txt` at repo root holds `PROXMOX API URL`,
  `PROXMOX TOKEN ID`, `PROXMOX TOKEN SECRET`. It is **git-ignored** and never
  committed, logged, or sent anywhere. `deploy-scanner.sh` reads it and passes the
  values to Terraform via `TF_VAR_*` environment variables (not written into the repo).
  The `PROXMOX TOKEN ID` field is confirmed to be the full `USER@REALM!TOKENID`
  form, so the provider's `api_token` is assembled as `<TOKEN ID>=<TOKEN SECRET>`.
- **No node SSH (confirmed by operator):** the provider must NOT be given an `ssh`
  block and must touch only the Proxmox **API**. This is feasible because:
  - `download_file` fetches the image via the API (the node pulls the URL), and
  - a VM disk created with `import_from` pointing at an **uncompressed** image is
    imported server-side via the API on **Proxmox ≥ 8.2** (the node is **9.x**).
  Constraints this imposes: use the **uncompressed** Ubuntu `.img` (qcow2), never a
  `.xz`-compressed image (those force the SSH `file_id` path); and use **no custom
  cloud-init snippets** (`user_data_file_id` etc. require SSH) — only the native
  `initialization` block, which is API-only.
- **VM specs:** 2 vCPU, 2 GB RAM, 20 GB disk, plus the provision-time ≥2 GB swapfile.
- **Ubuntu 24.04** cloud image (uncompressed `.img`; matches `provision.sh`).
- **Datastore `local`** must accept the downloaded image's content type (`import` on
  PVE 9 directory storage). If it doesn't, the apply fails at download with a clear
  Proxmox error — an operator storage-config fix, not a code change.
- Commit attribution lines (Co-Authored-By + Claude-Session) on every commit.

## Approaches considered

1. **(chosen) Separate Terraform root module + a `TARGET` switch in the one script.**
   Add `deploy/terraform-proxmox/`; `deploy-scanner.sh` gains `TARGET=aws|proxmox`
   (default `aws`) that selects the module, the preflight, and how the instance IP is
   resolved. All verbs and the shared layers stay identical.
   *Trade-off:* a modest refactor of `deploy-scanner.sh` to parameterize the
   target-specific pieces; everything else is reused. **Picked** because it keeps one
   operator CLI with one set of verbs and zero duplication of the stack/cert logic.

2. **A second script `deploy-scanner-proxmox.sh`.** Copy the wrapper, swap the infra
   bits. *Rejected:* duplicates ~300 lines of cert/rsync/compose logic that would
   then drift between the two targets.

3. **Clone a prebuilt Proxmox template instead of downloading the image.** *Rejected
   per operator:* they asked to "just create it" (no pre-made template). The API-only
   `download_file` + `import_from` path (chosen above) builds the VM from scratch
   without a template AND without node SSH, so this fallback is not needed.

4. **Proxmox firewall (provider-managed) instead of in-VM ufw.** Centralized.
   *Rejected per operator:* they chose ufw; it also keeps the firewall self-contained
   in the VM/provisioning and independent of datacenter-level firewall settings.

## The how (decided)

### New: `deploy/terraform-proxmox/` (bpg provider)
- `provider "proxmox"` configured from vars `proxmox_endpoint`, `proxmox_api_token`
  (format `USER@REALM!TOKENID=SECRET`, assembled from `keys.txt`) and
  `proxmox_insecure` (default true for a homelab self-signed Proxmox cert).
  **No `ssh` block** — API-only.
- `proxmox_virtual_environment_download_file` pulls the uncompressed Ubuntu 24.04
  cloud `.img` to datastore `local` (via the API).
- `proxmox_virtual_environment_vm` on node `Px`: 2 cores / 2048 MB; a disk on `lvm`
  created with **`import_from`** = the downloaded image (API-side import, PVE 9),
  resized to 20 GB; NIC on `vmbr0`; QEMU guest agent enabled; and an `initialization`
  block (cloud-init, API-only): static `ip_config` 192.168.0.169/24 gw 192.168.0.1,
  DNS 8.8.8.8, hostname `scanner`, `user_account` **username `ubuntu`** with the
  operator's SSH public key.
- **VM login user + sudo (my call):** user `ubuntu` via Proxmox `ciuser`, which
  **inherits the Ubuntu cloud image's default `ubuntu` user and its NOPASSWD sudo**
  (`/etc/sudoers.d/90-cloud-init-users`) — no snippet, no SSH. So the shared wrapper's
  non-interactive `rsync --rsync-path="sudo rsync"` and `sudo bash provision.sh` work,
  and `SSH_USER` stays `ubuntu` on both targets.
- Variables mirror AWS where sensible (`project_tag`, `ssh_public_key_path`) plus the
  Proxmox facts above, each with the operator's values as defaults so a bare apply works.
- `outputs.tf`: `public_ip` = the static IP (so the shared wrapper's `instance_ip`
  contract is unchanged).
- `*.tfvars` and `keys.txt` git-ignored; a committed `terraform.tfvars.example`
  documents every variable. The build adds `/keys.txt`, `*.tfvars`, and
  `deploy/terraform-proxmox/.terraform/` to `.gitignore` (none are ignored today).

### Changed: `deploy-scanner.sh` — target abstraction
- `TARGET="${TARGET:-aws}"`; validate `aws|proxmox`.
- `TF_DIR` becomes target-specific (`deploy/terraform` vs `deploy/terraform-proxmox`).
- **Preflight** per target: AWS unchanged; Proxmox checks `terraform ssh rsync curl
  openssl docker`, that `keys.txt` exists and parses, and exports
  `TF_VAR_proxmox_endpoint` / `TF_VAR_proxmox_api_token` from it.
- **Instance IP:** AWS reads `tf output`; Proxmox also reads `tf output` (the static
  IP), so `require_instance`, SSH, rsync, and all compose verbs work unchanged.
- `tf_var_args` is target-specific (AWS keeps `operator_cidr=my_cidr`; Proxmox passes
  the Proxmox facts). `my_cidr` is AWS-only.
- Shared verbs `cert/up/update/rebuild/down/ssh/tunnel/logs/scan/add-store` are
  unchanged in behavior; `up` runs the same rsync + `provision.sh` + ready print,
  and sets `SCANNER_SETUP_UFW=1` for the Proxmox target.
- `down` = `terraform destroy` (destroys the VM) preceded by best-effort `compose
  down -v`, same as AWS.

### Changed: `deploy/provision.sh` — ufw (guarded, shared)
- Add an idempotent ufw stanza — install ufw, `ufw default deny incoming`,
  `ufw allow 22`, `ufw allow 443`, `ufw --force enable` — guarded by
  `SCANNER_SETUP_UFW=1`, which the **Proxmox** target sets. AWS does not set it (the
  security group already enforces the lockdown), so the AWS path is unchanged.
  Ordering: allow 22 **before** enabling, so the SSH session is never cut off.
- Everything else in `provision.sh` (swap, Docker install, compose up) is unchanged
  and shared.

### cloud-init
- Proxmox cloud-init is the bpg `initialization` block (static IP + SSH key +
  hostname). `provision.sh` over SSH does the real work, exactly as on AWS — cloud-init
  does not install anything itself.

## What's left to the builder

- Pin a current bpg release (API-only `import_from` is well-supported on recent
  versions; latest is ~v0.123) and the exact resource argument names (download
  content-type, `import_from`/resize syntax, guest-agent/readiness wait). The image
  URL must be the **uncompressed** Ubuntu 24.04 `.img` (not `.img.xz`), with a checksum.
- The readiness wait before rsync: AWS waits on SSH + `cloud-init status`; Proxmox
  waits on SSH to the static IP. Reuse the AWS `wait_for_ssh`.
- `keys.txt` parsing (tolerant of the `KEY = value` spacing in the file).
- Tests (mirroring Task 4's `wrapper-checks.sh`): `terraform validate`/`fmt` for the
  Proxmox module; `bash -n`; `TARGET=proxmox` selects the right module and preflight;
  the ufw stanza is present and guarded by `SCANNER_SETUP_UFW`; `keys.txt` is
  git-ignored; the token never appears in any committed file. No live Proxmox is
  touched (stubbed, like the AWS checks).
- Real-Proxmox acceptance (`cert` → `TARGET=proxmox up` → browse → Run scan → `down`)
  is operator-run, like the AWS acceptance step.

## Security / privacy

- `keys.txt` and any `*.tfvars` are git-ignored; the Proxmox token reaches Terraform
  only through process env (`TF_VAR_*`), never a committed or world-readable repo file.
- The Proxmox endpoint/token and the LAN topology are the operator's private
  infrastructure details — never sent to any external service.
- Self-signed TLS + basic-auth edge are unchanged from the AWS design.
