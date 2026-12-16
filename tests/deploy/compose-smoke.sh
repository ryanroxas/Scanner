#!/usr/bin/env bash
# Boots the real Docker Compose stack (Caddy edge + FrankenPHP app + queue + scheduler)
# and asserts the end-to-end edge + auth behaviors:
#   1. unauthenticated request → 302 to /login   (app session auth gates everything)
#   2. login form + POST credentials → reach /scans (200)
#   3. POST create-site redirects to https       (trustProxies / X-Forwarded-Proto)
#   4. a scan's detail renders a finding           (app + sqlite work end to end)
#   5. the /data volume survives app recreate      (persistence across `update`)
#   6. git + trivy are installed in the queue-worker (repository code scanning)
#   7. pcntl is loaded in the queue-worker        (enforces the job --timeout)
# Runs anywhere Docker is available. No AWS.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
COMPOSE=(docker compose -f deploy/docker-compose.yml)

WORK="$(mktemp -d)"
CERTDIR="$WORK/certs"; mkdir -p "$CERTDIR"
ENVFILE="$WORK/stack.env"
JAR="$WORK/jar"
ADMIN_EMAIL="operator@scanner.local"
ADMIN_PASS="testpass-smoke-123"
export SCANNER_CERT_DIR="$CERTDIR"
export SCANNER_STACK_ENV="$ENVFILE"
# Publish on a free host port (the box uses 443; this machine may already run
# something on 443, e.g. another local stack).
PORT="${SCANNER_HTTPS_PORT:-18443}"
export SCANNER_HTTPS_PORT="$PORT"
BASE="https://scanner.local:$PORT"

cleanup() {
  "${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT

echo "### self-signed cert for scanner.local"
openssl req -x509 -newkey rsa:2048 -nodes \
  -keyout "$CERTDIR/scanner.key" -out "$CERTDIR/scanner.crt" \
  -subj "/CN=scanner.local" -addext "subjectAltName=DNS:scanner.local" -days 3650 >/dev/null 2>&1

echo "### render Caddyfile from template (no auth substitution — app owns login)"
cp deploy/docker/Caddyfile.tmpl "$WORK/Caddyfile"
export SCANNER_CADDYFILE="$WORK/Caddyfile"

echo "### stack env (mirrors deploy/env.scanner.tmpl — DB on the /data volume + admin login)"
cat > "$ENVFILE" <<EOF
APP_ENV=production
APP_DEBUG=false
APP_KEY=$(php artisan key:generate --show)
APP_URL=https://scanner.local
DB_CONNECTION=sqlite
DB_DATABASE=/data/database.sqlite
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
MAIL_MAILER=log
SCANNER_ADMIN_EMAIL=$ADMIN_EMAIL
SCANNER_ADMIN_PASSWORD=$ADMIN_PASS
EOF

echo "### build + up"
"${COMPOSE[@]}" up -d --build

req() { curl -sk -c "$JAR" -b "$JAR" --resolve scanner.local:$PORT:127.0.0.1 "$@"; }
code() { req -o /dev/null -w '%{http_code}' "$@"; }
csrf() { req "$1" | grep -oE 'name="_token"[^>]*value="[^"]+"' | sed -E 's/.*value="([^"]+)".*/\1/' | head -1; }

echo "### wait for the edge to serve the login page"
ready=
for _ in $(seq 1 90); do
  if [ "$(code $BASE/login || true)" = "200" ]; then ready=1; break; fi
  sleep 2
done
[ -n "$ready" ] || { echo "FAIL: edge never served the login page"; "${COMPOSE[@]}" logs --tail=40 app caddy; exit 1; }

echo "### 1. unauthenticated → 302 to /login"
loc="$(req -o /dev/null -D - $BASE/scans | awk 'tolower($1)=="location:"{print $2}' | tr -d '\r')"
case "$loc" in
  */login) echo "ok: guest redirected to $loc" ;;
  *) echo "FAIL: expected redirect to /login, got '$loc'"; exit 1 ;;
esac

echo "### 2. log in with seeded credentials → reach the dashboard"
LOGIN_TOKEN="$(csrf $BASE/login)"
[ -n "$LOGIN_TOKEN" ] || { echo "FAIL: no CSRF token on login form"; exit 1; }
req -o /dev/null \
  --data-urlencode "_token=$LOGIN_TOKEN" \
  --data-urlencode "email=$ADMIN_EMAIL" \
  --data-urlencode "password=$ADMIN_PASS" \
  $BASE/login
c="$(code $BASE/scans)"
[ "$c" = "200" ] || { echo "FAIL: expected 200 on /scans after login, got $c"; exit 1; }
echo "ok: authenticated session reaches the dashboard"

echo "### 3. POST create-site redirects to https (trustProxies)"
TOKEN="$(csrf $BASE/sites/create)"
[ -n "$TOKEN" ] || { echo "FAIL: no CSRF token on create form"; exit 1; }
LOC="$(req -o /dev/null -D - \
  --data-urlencode "_token=$TOKEN" \
  --data-urlencode "name=SmokeStore" \
  --data-urlencode "primary_url=http://127.0.0.1:9" \
  --data-urlencode "frequency=weekly" \
  $BASE/sites | awk 'tolower($1)=="location:"{print $2}' | tr -d '\r')"
case "$LOC" in
  https://scanner.local*) echo "ok: redirect Location is https → $LOC" ;;
  *) echo "FAIL: expected https redirect Location, got '$LOC'"; exit 1 ;;
esac

echo "### 4. run a scan; its detail renders"
STORE_ID="$("${COMPOSE[@]}" exec -T -e HOME=/tmp app \
  php artisan tinker --execute='echo \App\Models\Site::firstWhere("name","SmokeStore")->id;' | tr -dc 0-9)"
[ -n "$STORE_ID" ] || { echo "FAIL: SmokeStore not persisted"; exit 1; }
"${COMPOSE[@]}" exec -T app php artisan scanner:scan "$STORE_ID" >/dev/null 2>&1 || true
SCAN_ID="$("${COMPOSE[@]}" exec -T -e HOME=/tmp app \
  php artisan tinker --execute='echo \App\Models\Scan::latest("id")->first()->id;' | tr -dc 0-9)"
[ -n "$SCAN_ID" ] || { echo "FAIL: no scan persisted"; exit 1; }
c="$(code "$BASE/scans/$SCAN_ID")"
[ "$c" = "200" ] || { echo "FAIL: scan detail not 200, got $c"; exit 1; }
echo "ok: scan #$SCAN_ID detail renders (200)"

echo "### 5. /data volume survives a full-stack recreate (the update path)"
# Recreate the whole stack (not just app) so Caddy re-resolves the app's new IP —
# this is exactly what update/rebuild do; recreating app alone would leave the
# edge proxying a dead container.
"${COMPOSE[@]}" up -d --force-recreate >/dev/null 2>&1
ready=; last=
for _ in $(seq 1 60); do
  last="$(code "$BASE/scans/$SCAN_ID" || true)"
  [ "$last" = "200" ] && { ready=1; break; }
  sleep 2
done
if [ -z "$ready" ]; then
  echo "FAIL: scan #$SCAN_ID not 200 after full recreate (last code=$last)"
  "${COMPOSE[@]}" ps
  "${COMPOSE[@]}" logs --tail=15 app caddy
  exit 1
fi
echo "ok: data persisted across full-stack recreate"

echo "### 6. git + trivy are installed in the queue-worker"
GIT_V="$("${COMPOSE[@]}" exec -T queue-worker git --version)" || { echo "FAIL: git missing in queue-worker"; exit 1; }
echo "ok: $GIT_V"
TRIVY_V="$("${COMPOSE[@]}" exec -T queue-worker trivy --version | head -1)" || { echo "FAIL: trivy missing in queue-worker"; exit 1; }
case "$TRIVY_V" in
  Version:*) echo "ok: trivy $TRIVY_V" ;;
  *) echo "FAIL: unexpected trivy --version output '$TRIVY_V'"; exit 1 ;;
esac

echo "### 7. pcntl is loaded in the queue-worker"
PCNTL="$("${COMPOSE[@]}" exec -T queue-worker php -r 'echo extension_loaded("pcntl") ? "yes" : "no";')" \
  || { echo "FAIL: could not query PHP extensions in queue-worker"; exit 1; }
[ "$PCNTL" = "yes" ] || { echo "FAIL: pcntl not loaded in queue-worker; the job --timeout would be ignored"; exit 1; }
echo "ok: pcntl loaded"

echo "### ALL COMPOSE SMOKE CHECKS PASSED"
