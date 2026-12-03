#!/bin/sh
# App container: ensure the SQLite file on the /data volume, migrate, then serve
# Laravel in classic (non-worker) FrankenPHP mode. No config/route cache — the
# `/` redirect is a closure (route:cache can't serialize it) and per-request
# bootstrap cost is irrelevant at single-operator scale.
set -e

mkdir -p /data
[ -f /data/database.sqlite ] || : > /data/database.sqlite

php artisan migrate --force

exec frankenphp php-server --listen :8000 --root /app/public
