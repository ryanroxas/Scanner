#!/usr/bin/env bash
#
# proxmox-checks.sh — lint + behavioral checks for the Proxmox deploy path.
# No live Proxmox: the module is validated statically; the wrapper paths run
# against stubs and a temp keys.txt. Run from anywhere.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

TF=deploy/terraform-proxmox

# ---------------------------------------------------------------------------
echo "### 1. terraform validate + fmt (proxmox module)"
terraform -chdir="$TF" init -backend=false -input=false >/dev/null
terraform -chdir="$TF" validate >/dev/null
echo "ok: terraform validate"
terraform -chdir="$TF" fmt -check -recursive >/dev/null
echo "ok: terraform fmt"

# ---------------------------------------------------------------------------
echo "### 2. module is API-only (no ssh block, uncompressed image, download+import)"
! grep -Eq 'ssh[[:space:]]*\{' "$TF/main.tf" || { echo "FAIL: module has an ssh block (breaks the no-node-SSH guarantee)"; exit 1; }
grep -q 'proxmox_virtual_environment_download_file' "$TF/main.tf" || { echo "FAIL: no download_file"; exit 1; }
grep -q 'import_from' "$TF/main.tf" || { echo "FAIL: disk does not use import_from"; exit 1; }
! grep -Eiq '\.(xz|zst|gz|bz2)"' "$TF"/*.tf || { echo "FAIL: compressed image URL (forces the SSH file_id path)"; exit 1; }
grep -q 'output "public_ip"' "$TF/outputs.tf" || { echo "FAIL: no public_ip output"; exit 1; }
echo "ok: API-only module shape"

echo "### PROXMOX MODULE CHECKS PASSED"
