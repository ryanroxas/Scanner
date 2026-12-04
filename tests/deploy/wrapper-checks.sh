#!/usr/bin/env bash
#
# wrapper-checks.sh — lint + behavioral checks for the dockerized infra wrapper.
# No AWS, no SSH: terraform is validated statically; the drift-abort and
# cert/secrets paths run against stubs and a temp secrets dir. Run from anywhere.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# ---------------------------------------------------------------------------
echo "### 1. terraform validate + fmt"
terraform -chdir=deploy/terraform init -backend=false -input=false >/dev/null
terraform -chdir=deploy/terraform validate >/dev/null
echo "ok: terraform validate"
terraform -chdir=deploy/terraform fmt -check -recursive >/dev/null
echo "ok: terraform fmt"

# ---------------------------------------------------------------------------
echo "### 2. security group opens 443 from the operator CIDR"
# The 443 ingress block must reference var.operator_cidr (same lock-down as 22).
awk '/ingress[[:space:]]*{/{b=1} b&&/443/{p=1} b&&/operator_cidr/&&p{ok=1} /}/{b=0;p=0} END{exit ok?0:1}' \
  deploy/terraform/main.tf
echo "ok: 443 ingress from var.operator_cidr"

# ---------------------------------------------------------------------------
echo "### 3. shell lint + every verb documented"
bash -n deploy-scanner.sh
bash -n deploy/provision.sh
echo "ok: bash -n"
help_out="$(./deploy-scanner.sh help 2>&1 || true)"
for verb in up update rebuild down ssh tunnel logs scan add-store cert; do
  grep -qw "$verb" <<<"$help_out" || { echo "FAIL: verb '$verb' not in usage"; exit 1; }
done
echo "ok: all verbs documented"

# ---------------------------------------------------------------------------
echo "### 4. provision installs docker + swap"
grep -q 'swapon' deploy/provision.sh || { echo "FAIL: no swap stanza"; exit 1; }
grep -Eq 'download\.docker\.com|docker-ce|docker-compose-plugin' deploy/provision.sh \
  || { echo "FAIL: no docker install"; exit 1; }
grep -q 'apt-get upgrade -y' deploy/provision.sh || { echo "FAIL: base-image patch dropped"; exit 1; }
grep -q 'docker compose' deploy/provision.sh || { echo "FAIL: provision does not bring the stack up"; exit 1; }
echo "ok: provision has swap + docker + compose up"

# ---------------------------------------------------------------------------
echo "### 5. cert generates secrets once and is idempotent (stable APP_KEY)"
SEC="$TMP/secrets"
SCANNER_SECRETS_DIR="$SEC" SCANNER_ADMIN_PASSWORD=testpass ./deploy-scanner.sh cert >/dev/null
for f in scanner.crt scanner.key scanner.env Caddyfile; do
  [ -f "$SEC/$f" ] || { echo "FAIL: cert did not create $f"; exit 1; }
done
grep -qE '^APP_KEY=.+' "$SEC/scanner.env" || { echo "FAIL: scanner.env has no APP_KEY"; exit 1; }
grep -qE '^SCANNER_ADMIN_EMAIL=.+' "$SEC/scanner.env" || { echo "FAIL: scanner.env has no admin email"; exit 1; }
grep -qE '^SCANNER_ADMIN_PASSWORD=.+' "$SEC/scanner.env" || { echo "FAIL: scanner.env has no admin password"; exit 1; }
# The app owns auth now: the rendered Caddyfile proxies but must NOT basic-auth.
grep -q 'reverse_proxy' "$SEC/Caddyfile" || { echo "FAIL: Caddyfile has no reverse_proxy"; exit 1; }
! grep -qi 'basic_auth' "$SEC/Caddyfile" || { echo "FAIL: Caddyfile still carries basic_auth"; exit 1; }
KEY1="$(grep '^APP_KEY=' "$SEC/scanner.env")"
PW1="$(grep '^SCANNER_ADMIN_PASSWORD=' "$SEC/scanner.env")"
CRT1="$(stat -c %Y "$SEC/scanner.crt")"
sleep 1
SCANNER_SECRETS_DIR="$SEC" SCANNER_ADMIN_PASSWORD=different ./deploy-scanner.sh cert >/dev/null
KEY2="$(grep '^APP_KEY=' "$SEC/scanner.env")"
PW2="$(grep '^SCANNER_ADMIN_PASSWORD=' "$SEC/scanner.env")"
CRT2="$(stat -c %Y "$SEC/scanner.crt")"
[ "$KEY1" = "$KEY2" ] || { echo "FAIL: APP_KEY changed on second cert run"; exit 1; }
[ "$PW1" = "$PW2" ] || { echo "FAIL: admin password changed on second cert run"; exit 1; }
[ "$CRT1" = "$CRT2" ] || { echo "FAIL: cert overwrote existing scanner.crt"; exit 1; }
echo "ok: cert idempotent, APP_KEY + admin login + cert stable"

# ---------------------------------------------------------------------------
echo "### 6. update aborts on terraform drift (plan exit 2)"
STUB="$TMP/bin"; mkdir -p "$STUB"
cat > "$STUB/terraform" <<'EOF'
#!/usr/bin/env bash
for a in "$@"; do
  case "$a" in
    plan)   exit 2 ;;                 # detailed-exitcode: changes pending (drift)
    output) echo "203.0.113.9"; exit 0 ;;
  esac
done
exit 0
EOF
cat > "$STUB/aws" <<'EOF'
#!/usr/bin/env bash
case "$*" in
  *get-caller-identity*) echo '{"Account":"123"}' ;;
  *describe-vpcs*)       echo "vpc-12345678" ;;
esac
exit 0
EOF
cat > "$STUB/curl" <<'EOF'
#!/usr/bin/env bash
echo "203.0.113.9"
EOF
for s in terraform aws curl; do chmod +x "$STUB/$s"; done
ln -s "$(command -v ssh)"   "$STUB/ssh"
ln -s "$(command -v rsync)" "$STUB/rsync"
touch "$TMP/key.pub"
set +e
PATH="$STUB:$PATH" SSH_KEY="$TMP/key.pub" SCANNER_SECRETS_DIR="$SEC" \
  ./deploy-scanner.sh update >"$TMP/update.out" 2>&1
rc=$?
set -e
[ "$rc" -ne 0 ] || { echo "FAIL: update did not abort on drift"; cat "$TMP/update.out"; exit 1; }
grep -qiE 'drift|pending|rebuild' "$TMP/update.out" || { echo "FAIL: no drift message"; cat "$TMP/update.out"; exit 1; }
echo "ok: update aborts on drift"

echo "### 7. README documents the dockerized 443 stack, not the v1 runtime"
R=deploy/README.md
for bad in nginx php-fpm ondrej systemd 8080 /preview APP_ENV=local 2026-12-02; do
  ! grep -qiF "$bad" "$R" || { echo "FAIL: README still mentions '$bad' (v1 runtime)"; exit 1; }
done
for need in cert scanner.local caddy; do
  grep -qiF "$need" "$R" || { echo "FAIL: README missing '$need'"; exit 1; }
done
echo "ok: README reflects the dockerized stack"

echo "### 8. compose env_file default + templates use scanner.env (the real file)"
grep -q 'secrets/scanner.env' deploy/docker-compose.yml || { echo "FAIL: compose env_file default is not scanner.env"; exit 1; }
! grep -q 'secrets/stack.env' deploy/docker-compose.yml || { echo "FAIL: compose still references stack.env"; exit 1; }
! grep -qi 'stack\.env' deploy/env.scanner.tmpl || { echo "FAIL: env template still references stack.env"; exit 1; }
echo "ok: scanner.env naming consistent"

echo "### ALL WRAPPER CHECKS PASSED"
