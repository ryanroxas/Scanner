#!/usr/bin/env bash
#
# provision.sh — idempotent in-VM setup for the JROX Scanner.
#
# Run as root with no arguments (deploy-scanner.sh does this over SSH after the
# app tree is rsync'd to /var/www/scanner). Safe to re-run.
#
# Service activation (systemd units, nginx reload) is guarded behind a
# systemd-availability check so the SAME script can be exercised inside a plain
# container (no pid1 systemd) for testing; on the real EC2 instance systemd is
# present, so services are enabled and started. Real activation is verified in
# the end-to-end acceptance task.

set -euo pipefail

APP_DIR=/var/www/scanner
APP_USER=www-data
PHP=/usr/bin/php

export DEBIAN_FRONTEND=noninteractive
export COMPOSER_ALLOW_SUPERUSER=1

log() { printf '\n==> %s\n' "$*"; }
as_app() { runuser -u "$APP_USER" -- "$@"; }
have_systemd() { [ -d /run/systemd/system ]; }

log "Adding ondrej/php PPA (PHP 8.4 — required: composer.lock pins Symfony 8.1 which needs php>=8.4.1; Ubuntu 24.04 ships only 8.3)"
apt-get update -y
apt-get install -y software-properties-common ca-certificates
add-apt-repository -y ppa:ondrej/php
apt-get update -y

log "Patching the base image (every up/rebuild fully updates installed packages)"
apt-get upgrade -y

log "Installing packages"
apt-get install -y \
  php8.4-cli php8.4-fpm php8.4-mbstring php8.4-xml php8.4-curl \
  php8.4-sqlite3 php8.4-zip php8.4-bcmath php8.4-intl \
  composer nginx

log "Pinning the default php to 8.4 (the composer apt package can pull in 8.3 as a dep)"
update-alternatives --set php /usr/bin/php8.4

log "Raising PHP CLI memory_limit to 512M (advisory-sync headroom)"
mkdir -p /etc/php/8.4/cli/conf.d
printf 'memory_limit = 512M\n' > /etc/php/8.4/cli/conf.d/99-scanner.ini

cd "$APP_DIR"

log "Installing Composer dependencies"
composer install --no-dev --optimize-autoloader --no-interaction

log "Ensuring .env"
if [ ! -f .env ]; then
  cp deploy/env.scanner.tmpl .env
fi

log "Ensuring SQLite database file and writable storage"
mkdir -p database storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
touch database/database.sqlite

log "Setting ownership to ${APP_USER}"
chown -R "${APP_USER}:${APP_USER}" "$APP_DIR"

log "Generating APP_KEY if absent"
if ! grep -qE '^APP_KEY=.+' .env; then
  as_app "$PHP" artisan key:generate --force
fi

log "Clearing cached config so the instance .env is authoritative (must precede migrate)"
# config:clear only (filesystem). The broader clear-all command also clears the DB
# cache store, which needs the 'cache' table that migrate has not created yet.
as_app "$PHP" artisan config:clear

log "Running migrations"
as_app "$PHP" artisan migrate --force

log "Installing systemd units and nginx site"
install -m 0644 deploy/systemd/scanner-queue.service      /etc/systemd/system/scanner-queue.service
install -m 0644 deploy/systemd/scanner-schedule.service   /etc/systemd/system/scanner-schedule.service
install -m 0644 deploy/systemd/scanner-schedule.timer     /etc/systemd/system/scanner-schedule.timer
install -m 0644 deploy/nginx/scanner.conf                 /etc/nginx/sites-available/scanner
ln -sf /etc/nginx/sites-available/scanner /etc/nginx/sites-enabled/scanner
rm -f /etc/nginx/sites-enabled/default

if have_systemd; then
  log "Activating services (systemd present)"
  systemctl daemon-reload
  systemctl enable --now php8.4-fpm
  nginx -t
  systemctl enable --now nginx
  systemctl reload nginx
  systemctl enable --now scanner-queue.service
  systemctl enable --now scanner-schedule.timer
else
  log "systemd not present (container?) — skipping service activation"
  nginx -t || true
fi

log "Seeding advisory cache (best-effort)"
as_app "$PHP" artisan scanner:advisory-sync || log "advisory-sync skipped/failed (non-fatal; daily scheduler retries)"

log "Provision complete"
