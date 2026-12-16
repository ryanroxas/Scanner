#!/bin/sh
# App container: ensure the SQLite file on the /data volume, migrate, then serve
# Laravel in classic (non-worker) FrankenPHP mode. No config/route cache — the
# `/` redirect is a closure (route:cache can't serialize it) and per-request
# bootstrap cost is irrelevant at single-operator scale.
set -e

mkdir -p /data
[ -f /data/database.sqlite ] || : > /data/database.sqlite

php artisan migrate --force

# Seed/refresh the single admin login from SCANNER_ADMIN_EMAIL/PASSWORD
# (no-op when unset). Idempotent.
php artisan scanner:operator

# First run: fetch the Trivy vulnerability DB if the shared cache (on the
# scanner-storage volume) has none yet. Scans run offline and never download
# it; the scheduler refreshes it daily. Runs in the background so a slow or
# failed download never delays or blocks the app — failure only warns.
TRIVY_CACHE_DIR="${SCANNER_TRIVY_CACHE_DIR:-/app/storage/app/trivy-cache}"
if [ ! -f "$TRIVY_CACHE_DIR/db/trivy.db" ]; then
  echo "Trivy DB missing in $TRIVY_CACHE_DIR — downloading in the background"
  ( php artisan scanner:trivy-db-update \
      || echo "WARNING: Trivy DB download failed; code scans will error until 'php artisan scanner:trivy-db-update' succeeds (the scheduler retries daily)" >&2 ) &
fi

exec frankenphp php-server --listen :8000 --root /app/public
