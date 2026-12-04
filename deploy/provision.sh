#!/usr/bin/env bash
#
# provision.sh — idempotent in-VM setup for the dockerized JROX Scanner.
#
# Run as root with no arguments (deploy-scanner.sh does this over SSH after the
# app tree — including deploy/secrets/ — is rsync'd to /opt/scanner). Safe to
# re-run. It installs Docker Engine + the compose plugin, guarantees swap (so a
# t3.small can build the image without OOM), fully patches the base packages,
# and brings the compose stack up. All app runtime (PHP 8.4, the queue worker,
# the scheduler, the Caddy edge) lives in containers — nothing is installed on
# the host for it.

set -euo pipefail

APP_DIR=/opt/scanner
SWAPFILE=/swapfile

export DEBIAN_FRONTEND=noninteractive

log() { printf '\n==> %s\n' "$*"; }
die() { printf 'error: %s\n' "$*" >&2; exit 1; }

log "Ensuring ${SWAPFILE} swap (>=2G) so image builds don't OOM on a small box"
# Guarded + idempotent: only create/enable if this swapfile isn't already on.
if ! swapon --show=NAME --noheadings | grep -qx "$SWAPFILE"; then
  if [ ! -f "$SWAPFILE" ]; then
    fallocate -l 2G "$SWAPFILE" 2>/dev/null || dd if=/dev/zero of="$SWAPFILE" bs=1M count=2048
  fi
  chmod 600 "$SWAPFILE"
  mkswap "$SWAPFILE" 2>/dev/null || true
  swapon "$SWAPFILE"
fi
grep -q "^${SWAPFILE} " /etc/fstab || printf '%s none swap sw 0 0\n' "$SWAPFILE" >> /etc/fstab

log "Patching the base image (every up/rebuild fully updates installed packages)"
apt-get update -y
apt-get upgrade -y
apt-get install -y ca-certificates curl

log "Installing Docker Engine + compose plugin from Docker's official apt repo"
install -m 0755 -d /etc/apt/keyrings
if [ ! -f /etc/apt/keyrings/docker.asc ]; then
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
  chmod a+r /etc/apt/keyrings/docker.asc
fi
printf 'deb [arch=%s signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu %s stable\n' \
  "$(dpkg --print-architecture)" "$(. /etc/os-release && echo "$VERSION_CODENAME")" \
  > /etc/apt/sources.list.d/docker.list
apt-get update -y
# Pull the latest engine/compose each run so `rebuild` fully patches the stack.
apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
systemctl enable --now docker

# In-VM firewall, only where there's no cloud security group (Proxmox sets
# SCANNER_SETUP_UFW=1; AWS leaves it 0 and relies on its security group).
# `allow 22` MUST precede `--force enable`, or the live SSH session is cut off.
if [ "${SCANNER_SETUP_UFW:-0}" = "1" ]; then
  log "Configuring ufw (allow 22 + 443, deny the rest)"
  apt-get install -y ufw
  ufw default deny incoming
  ufw default allow outgoing
  ufw allow 22/tcp
  ufw allow 443/tcp
  ufw --force enable
fi

cd "$APP_DIR/deploy"

[ -f secrets/scanner.env ] \
  || die "secrets/scanner.env missing — run './deploy-scanner.sh cert' locally first (it holds the stable APP_KEY and the basic-auth hash, and is rsync'd up with the cert)."
[ -f secrets/Caddyfile ] \
  || die "secrets/Caddyfile missing — './deploy-scanner.sh cert' renders it from scanner.env."
[ -f secrets/scanner.crt ] && [ -f secrets/scanner.key ] \
  || die "secrets/scanner.{crt,key} missing — './deploy-scanner.sh cert' generates the self-signed cert."

log "Bringing the compose stack up (builds the app image; migrations run in the app entrypoint)"
# scanner.env is the operator-held stack env; the Caddyfile and cert default
# paths (secrets/Caddyfile, ./secrets) already match the compose file.
export SCANNER_STACK_ENV=secrets/scanner.env
docker compose up -d --build

log "Provision complete — stack is up on :443 (Caddy edge). Volumes persist across update/rebuild; 'down' wipes them."
docker compose ps
