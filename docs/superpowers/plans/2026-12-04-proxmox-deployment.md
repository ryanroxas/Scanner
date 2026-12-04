# Proxmox Deployment Option Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a `TARGET=proxmox` deployment path that stands the existing dockerized scanner stack up on a local Proxmox VM via Terraform, alongside the unchanged AWS path.

**Architecture:** A new `bpg/proxmox` Terraform root module creates the VM over the Proxmox **API only** (no node SSH): download the uncompressed Ubuntu 24.04 cloud image, create a VM whose disk uses `import_from`, and set a static IP + SSH key via the native cloud-init `initialization` block. `deploy-scanner.sh` gains a `TARGET=aws|proxmox` switch that selects the module, the preflight, and the Terraform vars; everything above the VM (`provision.sh`, the compose stack, the `cert` flow) is reused, with one guarded `ufw` step added for Proxmox.

**Tech Stack:** Terraform (`bpg/proxmox`), bash, the existing Docker/Caddy/FrankenPHP stack.

**Spec:** `docs/superpowers/specs/2026-12-04-proxmox-deployment-design.md`

## Global Constraints

- **Provider `bpg/proxmox`, API-only — the module has NO `ssh` block.** Download via `proxmox_virtual_environment_download_file`; VM disk via `import_from` (server-side import, Proxmox **9.x**). No cloud-init snippet files (`user_data_file_id` etc.) — only the native `initialization` block.
- **Image:** the **uncompressed** Ubuntu 24.04 cloud `.img` (qcow2) — never a `.xz`/compressed image.
- **Proxmox facts (variable defaults):** node `Px`; VM-disk datastore `lvm`; image datastore `local`; bridge `vmbr0`; static IP `192.168.0.169/24`; gateway `192.168.0.1`; DNS `8.8.8.8`.
- **VM login:** cloud-init user `ubuntu` (Proxmox `ciuser`), inheriting the image's default NOPASSWD sudo. `SSH_USER` stays `ubuntu` on both targets.
- **Credentials:** read from `keys.txt` (repo root): `PROXMOX API URL`, `PROXMOX TOKEN ID` (already the full `USER@REALM!TOKENID`), and the token secret line **whose key is misspelled `PROMOX TOKEN SECRET`** in the file. `api_token` = `<TOKEN ID>=<SECRET>`. Pass to Terraform only via `TF_VAR_proxmox_endpoint` / `TF_VAR_proxmox_api_token` env (never `-var` on argv, never a committed file).
- **VM specs:** 2 vCPU, 2048 MB RAM, 20 GB disk (+ the provision-time ≥2 GB swap).
- **Firewall:** in-VM `ufw` allowing only 22 + 443, added to `provision.sh` **guarded by `SCANNER_SETUP_UFW=1`** (set only for Proxmox; AWS relies on its security group). `allow 22` must precede `--force enable`.
- **AWS path unchanged;** `TARGET` defaults to `aws`.
- **.gitignore** adds `/keys.txt`, `*.tfvars`, `deploy/terraform-proxmox/.terraform/`.
- Commit attribution lines (Co-Authored-By + Claude-Session) on every commit.
- **TDD exception** (as in the AWS infra tasks): Terraform + bash are config, not unit-logic. Proof = `terraform validate`/`fmt`, `bash -n`, and stubbed behavioral checks (no live Proxmox/AWS). Record the Ruling at each task start.

## Review Focus

- **AWS path stays behaviorally unchanged** after the `TARGET` refactor — with `TARGET` unset, every AWS verb selects the AWS module/preflight exactly as before. Pinned in Task 2 (the existing `tests/deploy/wrapper-checks.sh` still passes unchanged).
- **The Proxmox token never leaks** into a committed file or the process argv (`ps`). Pinned in Task 2 (grep the tree + assert the token travels by `TF_VAR_*` env, and `keys.txt`/`*.tfvars` are git-ignored).
- **ufw never locks out SSH** — `allow 22` precedes `enable`, and the stanza is guarded so it never runs on AWS. Pinned in Task 2.
- **API-only guarantee can't silently regress** — the module must contain no `ssh {` block and no compressed image URL. Pinned in Task 1.
- **`keys.txt` parsing tolerates the real file** — `KEY = value` spacing and the misspelled `PROMOX TOKEN SECRET` key; a missing file fails with a clear message. Pinned in Task 2.

---

## Task 1: Proxmox Terraform module (`deploy/terraform-proxmox/`)

**Files:**
- Create: `deploy/terraform-proxmox/main.tf`, `variables.tf`, `outputs.tf`, `terraform.tfvars.example`
- Create: `tests/deploy/proxmox-checks.sh`

**Interfaces:**
- Produces (consumed by Task 2's wrapper):
  - Variable names: `proxmox_endpoint`, `proxmox_api_token`, `proxmox_insecure` (default `true`), `proxmox_node` (default `"Px"`), `vm_datastore` (`"lvm"`), `image_datastore` (`"local"`), `network_bridge` (`"vmbr0"`), `ip_cidr` (`"192.168.0.169/24"`), `gateway` (`"192.168.0.1"`), `dns` (`"8.8.8.8"`), `ssh_public_key_path` (`"~/.ssh/id_ed25519.pub"`), `project_tag` (`"jrox-scanner"`), `vcpus` (`2`), `memory_mb` (`2048`), `disk_gb` (`20`), `ubuntu_image_url` (an uncompressed noble `.img`).
  - Output: `public_ip` = the IP without the CIDR suffix (`element(split("/", var.ip_cidr), 0)`), so the wrapper's `instance_ip` contract (`tf output -raw public_ip`) is unchanged.

- [ ] **Step 1: Record the TDD-exception Ruling** in the ledger (config, not unit-logic; proof = validate/fmt + static checks).

- [ ] **Step 2: Write the checks** in `tests/deploy/proxmox-checks.sh` (bash, `set -euo pipefail`, cd to repo root). Assertions:
  - `terraform -chdir=deploy/terraform-proxmox init -backend=false` then `validate` → success; `fmt -check -recursive` → success.
  - API-only: `! grep -Eq 'ssh[[:space:]]*\{' deploy/terraform-proxmox/main.tf` (no ssh block).
  - Uses the API import path: `grep -q 'proxmox_virtual_environment_download_file'` and `grep -q 'import_from'` in `main.tf`.
  - Image is uncompressed: `! grep -Eiq '\.(xz|zst|gz|bz2)"' deploy/terraform-proxmox/*.tf`.
  - Output present: `grep -q 'output "public_ip"' deploy/terraform-proxmox/outputs.tf`.
  - Ends by printing `### PROXMOX MODULE CHECKS PASSED`.

- [ ] **Step 3: Run it, verify it fails** — `bash tests/deploy/proxmox-checks.sh` Expected: FAIL (module absent).

- [ ] **Step 4: Write the module.** `variables.tf` with the names/defaults above. `main.tf`: `terraform.required_providers.proxmox = { source = "bpg/proxmox", version = "~> 0.123" }`; `provider "proxmox" { endpoint = var.proxmox_endpoint; api_token = var.proxmox_api_token; insecure = var.proxmox_insecure }` (**no `ssh` block**); `proxmox_virtual_environment_download_file` (content type for an importable image) pulling `var.ubuntu_image_url` into `var.image_datastore` on `var.proxmox_node`; `proxmox_virtual_environment_vm` on `var.proxmox_node` — `cpu.cores = var.vcpus`, `memory.dedicated = var.memory_mb`, agent enabled, `network_device` on `var.network_bridge`, a `disk` on `var.vm_datastore` with `import_from` = the downloaded file id and `size = var.disk_gb`, and `initialization { dns { servers = [var.dns] } ip_config { ipv4 { address = var.ip_cidr; gateway = var.gateway } } user_account { username = "ubuntu"; keys = [trimspace(file(pathexpand(var.ssh_public_key_path)))] } }`. `outputs.tf`: `public_ip` per the interface. `terraform.tfvars.example`: every variable with a placeholder, and a comment that `proxmox_endpoint`/`proxmox_api_token` come from `keys.txt` via `TF_VAR_*` (leave them unset here).

- [ ] **Step 5: Run the checks, verify they pass** — `bash tests/deploy/proxmox-checks.sh` Expected: `### PROXMOX MODULE CHECKS PASSED`. (If `terraform init` cannot fetch the provider offline, note it in the ledger and run validate where network exists.)

- [ ] **Step 6: Commit** — `git add deploy/terraform-proxmox tests/deploy/proxmox-checks.sh && git commit`

**Completion:** `tests/deploy/proxmox-checks.sh` green; `terraform validate` success.

---

## Task 2: `deploy-scanner.sh` TARGET switch + `provision.sh` ufw + secrets wiring

**Files:**
- Modify: `deploy-scanner.sh` — add the target abstraction, `keys.txt` parsing, and the Proxmox `ufw` flag on `up`.
- Modify: `deploy/provision.sh` — add the guarded `ufw` stanza.
- Modify: `.gitignore` (repo root) — add `/keys.txt`, `*.tfvars`, `deploy/terraform-proxmox/.terraform/`.
- Modify: `tests/deploy/proxmox-checks.sh` — append the wrapper/ufw/secrets checks.

**Interfaces:**
- Consumes: Task 1's module path `deploy/terraform-proxmox` and its variable/output names; the shared `provision.sh`, compose stack, and `cert` flow (unchanged).
- Produces: `TARGET=aws|proxmox` operator CLI (same verbs); `SCANNER_KEYS_FILE` + `SCANNER_SETUP_UFW` env hooks (for tests and the Proxmox path).

- [ ] **Step 1: Record the TDD-exception Ruling** (bash; stubbed behavioral checks, no live infra).

- [ ] **Step 2: Append the failing checks** to `tests/deploy/proxmox-checks.sh`:
  - **Regression:** `bash tests/deploy/wrapper-checks.sh` still passes (AWS path unchanged).
  - **ufw guarded + ordered:** in `deploy/provision.sh`, a `ufw` stanza exists, is reached only under `SCANNER_SETUP_UFW`, has `ufw allow 22` **before** `ufw --force enable`, and allows `443`. (grep with line-order check via `awk`.)
  - **Token by env, not argv:** `grep -q 'TF_VAR_proxmox_api_token' deploy-scanner.sh` and `! grep -q '\-var .*proxmox_api_token' deploy-scanner.sh`.
  - **.gitignore:** `git check-ignore keys.txt` and `git check-ignore deploy/terraform-proxmox/.terraform` both succeed; a `foo.tfvars` is ignored; `terraform.tfvars.example` is **not** ignored.
  - **keys.txt parsing (stub):** write `$TMP/keys.txt` with spaced `PROXMOX API URL = https://pve:8006/`, `PROXMOX TOKEN ID = root@pam!scanner`, and the misspelled `PROMOX TOKEN SECRET = deadbeef`. With a stub `bin/` (`terraform` logging its args to a file and exiting 2 on `plan`; `ssh`/`rsync` symlinked; `curl` unused), run `TARGET=proxmox SCANNER_KEYS_FILE=$TMP/keys.txt SSH_KEY=$TMP/key.pub PATH=stub:$PATH ./deploy-scanner.sh update`; assert it exits non-zero (drift), the terraform arg-log contains `-chdir=` …`/deploy/terraform-proxmox`, and the log does **not** contain the secret `deadbeef` (token went via env).
  - **Missing keys.txt:** `TARGET=proxmox SCANNER_KEYS_FILE=$TMP/nope ./deploy-scanner.sh up` exits non-zero mentioning `keys.txt`.
  - **Unknown target:** `TARGET=bogus ./deploy-scanner.sh up` exits non-zero.
  - Ends printing `### PROXMOX WRAPPER CHECKS PASSED`.

- [ ] **Step 3: Run it, verify it fails** — `bash tests/deploy/proxmox-checks.sh` Expected: FAIL.

- [ ] **Step 4: Implement the wrapper changes** in `deploy-scanner.sh`:
  - `TARGET="${TARGET:-aws}"`; in `main`, reject anything but `aws|proxmox`.
  - Make `TF_DIR` target-specific (`deploy/terraform` vs `deploy/terraform-proxmox`).
  - Split `preflight` by target: AWS unchanged; **proxmox** checks `terraform ssh rsync curl openssl docker`, the SSH key file, then calls `load_proxmox_creds` (no aws/VPC checks).
  - Add `load_proxmox_creds`: read `${SCANNER_KEYS_FILE:-$SCRIPT_DIR/keys.txt}` (die if missing, message names `keys.txt`); extract the three values by matching the **stable suffixes** `API URL`, `TOKEN ID`, `TOKEN SECRET` (tolerating leading spaces, `KEY = value` spacing, and the `PROMOX` misspelling); `export TF_VAR_proxmox_endpoint="$url"` and `export TF_VAR_proxmox_api_token="${id}=${secret}"`; die if any is empty.
  - Split `tf_var_args`/`tf_var_args_destroy` by target: AWS unchanged (`operator_cidr=$(my_cidr)` …); **proxmox** passes `-var ssh_public_key_path=$SSH_KEY -var project_tag=$PROJECT_TAG` (facts come from defaults; creds from env). `my_cidr` is only called on the AWS path.
  - In `cmd_up`, run provisioning with the ufw flag on Proxmox: `remote "$ip" "sudo env SCANNER_SETUP_UFW=${SCANNER_SETUP_UFW_FLAG} bash ${REMOTE_APP_DIR}/deploy/provision.sh"`, where `SCANNER_SETUP_UFW_FLAG` is `1` for proxmox and `0`/unset for aws. All other `cmd_*` verbs, `rcompose`, `rsync_tree`, `cert`, `wait_for_ssh`, and the cloud-init wait are unchanged and shared.

- [ ] **Step 5: Implement the ufw stanza** in `deploy/provision.sh`, guarded by `[ "${SCANNER_SETUP_UFW:-0}" = "1" ]`: `apt-get install -y ufw`; `ufw default deny incoming`; `ufw default allow outgoing`; `ufw allow 22/tcp`; `ufw allow 443/tcp`; `ufw --force enable` (allow-22 before enable). Idempotent (re-running is safe). Place it after the Docker install, before/independent of `compose up`.

- [ ] **Step 6: Update `.gitignore`** (repo root): add `/keys.txt`, `*.tfvars`, `deploy/terraform-proxmox/.terraform/`.

- [ ] **Step 7: Run the checks, verify they pass** — `bash tests/deploy/proxmox-checks.sh` Expected: `### PROXMOX WRAPPER CHECKS PASSED`; and `bash tests/deploy/wrapper-checks.sh` still green.

- [ ] **Step 8: Commit** — `git add deploy-scanner.sh deploy/provision.sh .gitignore tests/deploy/proxmox-checks.sh && git commit`

**Completion:** `tests/deploy/proxmox-checks.sh` and `tests/deploy/wrapper-checks.sh` both green.

---

## Task 3 (BLOCKED — operator-run): real-Proxmox acceptance

Not executed in this plan: requires the operator's Proxmox API reachable and a free `192.168.0.169`. After merge the operator runs, from a checkout holding `keys.txt`:
`./deploy-scanner.sh cert` → `TARGET=proxmox ./deploy-scanner.sh up` → add `192.168.0.169 scanner.local` to `/etc/hosts` → trust `deploy/secrets/scanner.crt` → browse `https://scanner.local` → log in → **Run scan** → verify findings render → `TARGET=proxmox ./deploy-scanner.sh down`. Ledger as BLOCKED, mirroring the AWS acceptance step.

---

## Self-review notes

- **Spec coverage:** API-only module + image + static IP + user (spec "The how → New module") → Task 1; `TARGET` switch, keys parsing, ufw, `.gitignore` (spec "Changed: deploy-scanner.sh / provision.sh" + "Security") → Task 2; real-Proxmox (spec "What's left → acceptance") → Task 3.
- **Type consistency:** the Terraform variable/output names in Task 1's Interfaces are exactly what Task 2's `tf_var_args`/`instance_ip` consume (`public_ip`, `ssh_public_key_path`, `project_tag`, `TF_VAR_proxmox_*`).
- **Review Focus:** AWS-unchanged + token-leak + ufw-order + keys-parsing → Task 2 checks; API-only/no-ssh/no-compressed-image → Task 1 checks.
- **Proportion:** both tasks describe file responsibilities, signatures, and test assertions rather than full file bodies, per the config TDD-exception; the module/`main.tf` body is left to the builder beyond the pinned resource/argument names.
