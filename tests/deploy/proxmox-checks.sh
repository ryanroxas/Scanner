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
echo "### 2. module shape (ssh block for disk import, uncompressed image, download+import)"
# bpg performs import_from (and snippet uploads) over SSH to the node — the API
# cannot do them alone — so the provider MUST carry an ssh block.
grep -Eq 'ssh[[:space:]]*\{' "$TF/main.tf" || { echo "FAIL: provider missing the ssh block (bpg needs SSH for disk import)"; exit 1; }
grep -q 'proxmox_virtual_environment_download_file' "$TF/main.tf" || { echo "FAIL: no download_file"; exit 1; }
grep -q 'import_from' "$TF/main.tf" || { echo "FAIL: disk does not use import_from"; exit 1; }
! grep -Eiq '\.(xz|zst|gz|bz2)"' "$TF"/*.tf || { echo "FAIL: compressed image URL (unsupported by import_from)"; exit 1; }
grep -q 'output "public_ip"' "$TF/outputs.tf" || { echo "FAIL: no public_ip output"; exit 1; }
echo "ok: module shape (ssh + import_from)"

echo "### PROXMOX MODULE CHECKS PASSED"

# ===========================================================================
# Task 2: wrapper TARGET switch + ufw + secrets wiring
# ===========================================================================
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

echo "### 3. AWS wrapper checks still pass (TARGET refactor is non-regressive)"
bash tests/deploy/wrapper-checks.sh >/dev/null
echo "ok: AWS wrapper-checks.sh green"

echo "### 4. provision ufw stanza is guarded and ordered (allow 22 before enable)"
grep -q 'SCANNER_SETUP_UFW' deploy/provision.sh || { echo "FAIL: ufw not guarded by SCANNER_SETUP_UFW"; exit 1; }
grep -Eq 'ufw allow 443' deploy/provision.sh || { echo "FAIL: ufw does not allow 443"; exit 1; }
awk '
  /ufw allow 22/      {a=NR}
  /ufw --force enable/ {e=NR}
  END { exit (a && e && a < e) ? 0 : 1 }
' deploy/provision.sh || { echo "FAIL: ufw must allow 22 before --force enable"; exit 1; }
echo "ok: ufw guarded + 22-before-enable + 443"

echo "### 5. proxmox token travels by TF_VAR env, never on the terraform argv"
grep -q 'TF_VAR_proxmox_api_token' deploy-scanner.sh || { echo "FAIL: token not passed via TF_VAR env"; exit 1; }
! grep -Eq '\-var[= ].*proxmox_api_token' deploy-scanner.sh || { echo "FAIL: token passed as -var (would show in ps)"; exit 1; }
echo "ok: token via env only"

echo "### 6. secrets/state git-ignored; example tfvars not ignored"
git check-ignore -q keys.txt || { echo "FAIL: keys.txt not git-ignored"; exit 1; }
git check-ignore -q deploy/terraform-proxmox/.terraform || { echo "FAIL: .terraform not git-ignored"; exit 1; }
git check-ignore -q foo.tfvars || { echo "FAIL: *.tfvars not git-ignored"; exit 1; }
! git check-ignore -q deploy/terraform-proxmox/terraform.tfvars.example || { echo "FAIL: example tfvars wrongly ignored"; exit 1; }
echo "ok: gitignore correct"

echo "### 7. TARGET=proxmox parses keys.txt, selects the proxmox module, aborts on drift"
STUB="$TMP/bin"; mkdir -p "$STUB"; TFLOG="$TMP/tf.log"
cat > "$STUB/terraform" <<EOF
#!/usr/bin/env bash
echo "\$*" >> "$TFLOG"
for a in "\$@"; do case "\$a" in
  plan)   exit 2 ;;
  output) echo "192.168.0.169"; exit 0 ;;
esac; done
exit 0
EOF
chmod +x "$STUB/terraform"
ln -s "$(command -v ssh)" "$STUB/ssh"; ln -s "$(command -v rsync)" "$STUB/rsync"
# keys.txt with KEY = value spacing and the real file's PROMOX typo on the secret line
cat > "$TMP/keys.txt" <<'EOF'
PROXMOX API URL = https://pve.local:8006/
PROXMOX TOKEN ID = root@pam!scanner
PROMOX TOKEN SECRET = deadbeefsecret
EOF
touch "$TMP/key.pub"
set +e
PATH="$STUB:$PATH" TARGET=proxmox SCANNER_KEYS_FILE="$TMP/keys.txt" SSH_KEY="$TMP/key.pub" \
  ./deploy-scanner.sh update >"$TMP/update.out" 2>&1
rc=$?
set -e
[ "$rc" -ne 0 ] || { echo "FAIL: proxmox update did not abort on drift"; cat "$TMP/update.out"; exit 1; }
grep -q -- '-chdir=.*/deploy/terraform-proxmox' "$TFLOG" || { echo "FAIL: did not target the proxmox module"; cat "$TFLOG"; exit 1; }
! grep -q 'deadbeefsecret' "$TFLOG" || { echo "FAIL: token secret leaked onto the terraform argv"; exit 1; }
echo "ok: proxmox TARGET routing + keys parse + token-not-in-argv"

echo "### 8. missing keys.txt and unknown target fail clearly"
set +e
TARGET=proxmox SCANNER_KEYS_FILE="$TMP/nope.txt" ./deploy-scanner.sh up >"$TMP/nokeys.out" 2>&1
[ $? -ne 0 ] && grep -qi 'keys.txt' "$TMP/nokeys.out" || { echo "FAIL: missing keys.txt not reported"; cat "$TMP/nokeys.out"; exit 1; }
TARGET=bogus ./deploy-scanner.sh up >"$TMP/bogus.out" 2>&1
[ $? -ne 0 ] || { echo "FAIL: unknown TARGET accepted"; exit 1; }
set -e
echo "ok: missing keys.txt + unknown target rejected"

echo "### 9. TARGET=proxmox down loads creds, so terraform destroy has provider config"
# Regression for the leak: cmd_down skips preflight, so without an explicit
# load the destroy ran with TF_VAR_proxmox_* unset -> required-var error -> VM left running.
STUB2="$TMP/bin2"; mkdir -p "$STUB2"; ENVLOG="$TMP/down.env"
cat > "$STUB2/terraform" <<EOF
#!/usr/bin/env bash
for a in "\$@"; do case "\$a" in
  output)  echo "192.168.0.169"; exit 0 ;;
  destroy) [ -n "\${TF_VAR_proxmox_endpoint:-}" ] && echo set >> "$ENVLOG" || echo UNSET >> "$ENVLOG"; exit 0 ;;
esac; done
exit 0
EOF
chmod +x "$STUB2/terraform"
printf '#!/usr/bin/env bash\nexit 0\n' > "$STUB2/ssh"; chmod +x "$STUB2/ssh"   # swallow the best-effort compose-down
set +e
PATH="$STUB2:$PATH" TARGET=proxmox SCANNER_KEYS_FILE="$TMP/keys.txt" SSH_KEY="$TMP/key.pub" \
  ./deploy-scanner.sh down >"$TMP/down.out" 2>&1
set -e
grep -q set "$ENVLOG" 2>/dev/null || { echo "FAIL: terraform destroy ran without proxmox provider creds — the VM would leak"; cat "$TMP/down.out"; exit 1; }
echo "ok: proxmox down loads creds before destroy"

echo "### PROXMOX WRAPPER CHECKS PASSED"
