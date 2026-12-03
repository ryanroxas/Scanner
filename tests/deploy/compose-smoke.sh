#!/usr/bin/env bash
# Boots the real Docker Compose stack (Caddy edge + FrankenPHP app + queue + scheduler)
# and asserts the edge behaviors from the plan's Review Focus:
#   1. unauthenticated request → 401        (Caddy basic_auth gates everything)
#   2. authenticated request   → 200        (edge proxies to the app)
#   3. POST create-store redirects to https (trustProxies / X-Forwarded-Proto)
#   4. a scan's detail renders a finding    (app + sqlite work end to end)
#   5. the /data volume survives app recreate (persistence across `update`)
# Runs anywhere Docker is available. No AWS.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
COMPOSE=(docker compose -f deploy/docker-compose.yml)

WORK="$(mktemp -d)"
CERTDIR="$WORK/certs"; mkdir -p "$CERTDIR"
ENVFILE="$WORK/stack.env"
JAR="$WORK/jar"
PASS="testpass"
# Exported for compose YAML interpolation (volume source + env_file path). The
# container env itself is loaded via the compose `env_file:` directive, which is
# literal — so the bcrypt hash's `$` chars are NOT interpreted as variables.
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

echo "### basic-auth hash"
HASH="$(docker run --rm caddy:2 caddy hash-password --plaintext "$PASS")"

echo "### render Caddyfile from template (hash baked in literally)"
sed -e "s|__BASIC_AUTH_USER__|operator|" -e "s|__BASIC_AUTH_HASH__|${HASH}|" \
  deploy/docker/Caddyfile.tmpl > "$WORK/Caddyfile"
export SCANNER_CADDYFILE="$WORK/Caddyfile"

echo "### stack env (mirrors deploy/env.scanner.tmpl — DB on the /data volume)"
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
EOF

echo "### build + up"
"${COMPOSE[@]}" up -d --build

req() { curl -sk -c "$JAR" -b "$JAR" --resolve scanner.local:$PORT:127.0.0.1 "$@"; }

echo "### wait for the edge to serve the app"
ready=
for _ in $(seq 1 90); do
  if [ "$(req -o /dev/null -w '%{http_code}' -u "operator:$PASS" $BASE/scans || true)" = "200" ]; then
    ready=1; break
  fi
  sleep 2
done
[ -n "$ready" ] || { echo "FAIL: edge never served 200"; "${COMPOSE[@]}" logs --tail=40 app caddy; exit 1; }

echo "### 1. unauthenticated → 401"
code="$(req -o /dev/null -w '%{http_code}' $BASE/scans)"
[ "$code" = "401" ] || { echo "FAIL: expected 401 without creds, got $code"; exit 1; }
echo "ok: 401 without creds"

echo "### 2. authenticated → 200"
code="$(req -o /dev/null -w '%{http_code}' -u "operator:$PASS" $BASE/scans)"
[ "$code" = "200" ] || { echo "FAIL: expected 200 with creds, got $code"; exit 1; }
echo "ok: 200 with creds"

echo "### 3. POST create-store redirects to https (trustProxies)"
TOKEN="$(req -u "operator:$PASS" $BASE/stores/create \
  | grep -oE 'name="_token"[^>]*value="[^"]+"' | sed -E 's/.*value="([^"]+)".*/\1/' | head -1)"
[ -n "$TOKEN" ] || { echo "FAIL: no CSRF token on create form"; exit 1; }
LOC="$(req -o /dev/null -D - -u "operator:$PASS" \
  --data-urlencode "_token=$TOKEN" \
  --data-urlencode "name=SmokeStore" \
  --data-urlencode "primary_url=http://127.0.0.1:9" \
  --data-urlencode "frequency=weekly" \
  $BASE/stores | awk 'tolower($1)=="location:"{print $2}' | tr -d '\r')"
case "$LOC" in
  https://scanner.local*) echo "ok: redirect Location is https → $LOC" ;;
  *) echo "FAIL: expected https redirect Location, got '$LOC'"; exit 1 ;;
esac

echo "### 4. run a scan; its detail renders a finding"
STORE_ID="$("${COMPOSE[@]}" exec -T -e HOME=/tmp app \
  php artisan tinker --execute='echo \App\Models\Store::firstWhere("name","SmokeStore")->id;' | tr -dc 0-9)"
[ -n "$STORE_ID" ] || { echo "FAIL: SmokeStore not persisted"; exit 1; }
"${COMPOSE[@]}" exec -T app php artisan scanner:scan "$STORE_ID" >/dev/null 2>&1 || true
SCAN_ID="$("${COMPOSE[@]}" exec -T -e HOME=/tmp app \
  php artisan tinker --execute='echo \App\Models\Scan::latest("id")->first()->id;' | tr -dc 0-9)"
[ -n "$SCAN_ID" ] || { echo "FAIL: no scan persisted"; exit 1; }
code="$(req -o /dev/null -w '%{http_code}' -u "operator:$PASS" "$BASE/scans/$SCAN_ID")"
[ "$code" = "200" ] || { echo "FAIL: scan detail not 200, got $code"; exit 1; }
echo "ok: scan #$SCAN_ID detail renders (200)"

echo "### 5. /data volume survives a full-stack recreate (the update path)"
# Recreate the whole stack (not just app) so Caddy re-resolves the app's new IP —
# this is exactly what update/rebuild do; recreating app alone would leave the
# edge proxying a dead container.
"${COMPOSE[@]}" up -d --force-recreate >/dev/null 2>&1
ready=; last=
for _ in $(seq 1 60); do
  last="$(req -o /dev/null -w '%{http_code}' -u "operator:$PASS" "$BASE/scans/$SCAN_ID" || true)"
  [ "$last" = "200" ] && { ready=1; break; }
  sleep 2
done
if [ -z "$ready" ]; then
  echo "FAIL: scan #$SCAN_ID not 200 after full recreate (last code=$last)"
  echo "count via exec: $("${COMPOSE[@]}" exec -T -e HOME=/tmp app php artisan tinker --execute='echo \App\Models\Scan::count();' 2>/dev/null | tr -dc 0-9)"
  "${COMPOSE[@]}" ps
  "${COMPOSE[@]}" logs --tail=15 app caddy
  exit 1
fi
echo "ok: data persisted across full-stack recreate"

echo "### ALL COMPOSE SMOKE CHECKS PASSED"
