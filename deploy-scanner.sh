#!/usr/bin/env bash
#
# deploy-scanner.sh — one-command lifecycle for the JROX Scanner on a disposable
# AWS EC2 instance. Terraform owns the infrastructure; cloud-init + provision.sh
# set up the box; this script ties them together.
#
#   ./deploy-scanner.sh up        first-time create + provision
#   ./deploy-scanner.sh update    push local code to the live box (no rebuild)
#   ./deploy-scanner.sh rebuild   destroy + recreate (fresh DB + IP, fully patched)
#   ./deploy-scanner.sh down      destroy, back to zero
#   ./deploy-scanner.sh ssh       shell on the instance
#   ./deploy-scanner.sh tunnel    forward localhost:8080 -> instance:80 (view /preview)
#   ./deploy-scanner.sh add-store <url> [name]   create a store, enrolled in scheduling
#   ./deploy-scanner.sh scan <store-id>          run an on-demand scan
#   ./deploy-scanner.sh logs      tail the queue + scheduler journals
#
# Config via env (all optional):
#   REGION (us-east-1)  INSTANCE_TYPE (t3.small)  SSH_KEY (~/.ssh/id_ed25519.pub)
#   PROJECT_TAG (jrox-scanner)

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TF_DIR="$SCRIPT_DIR/deploy/terraform"
REMOTE_APP_DIR=/var/www/scanner
SSH_USER=ubuntu

REGION="${REGION:-us-east-1}"
INSTANCE_TYPE="${INSTANCE_TYPE:-t3.small}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/id_ed25519.pub}"
PROJECT_TAG="${PROJECT_TAG:-jrox-scanner}"

# Host-key handling for a disposable box with a recycled, ever-changing IP:
# keep verification ON (accept-new = trust-on-first-use, so an in-life key change
# is still caught) but in a DEDICATED known_hosts file, so the operator's real
# ~/.ssh/known_hosts is never touched. up/rebuild clears the stale entry for the
# instance's IP first (reset_known_host), so a recycled IP re-learns cleanly
# instead of aborting with a host-key mismatch.
# Residual: first-connection MITM is still possible under TOFU; acceptable for a
# single-operator lab box whose SG already restricts SSH to the operator's IP.
# Gold-standard hardening (future): pin the key from `aws ec2 get-console-output`.
KNOWN_HOSTS="${SCANNER_KNOWN_HOSTS:-$HOME/.ssh/known_hosts.jrox-scanner}"
SSH_OPTS="-o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=$KNOWN_HOSTS"

RSYNC_EXCLUDES=(
  --exclude='.git'
  --exclude='vendor/'
  --exclude='node_modules/'
  --exclude='.env'
  --exclude='database/*.sqlite'
  --exclude='bootstrap/cache/*.php'
  --exclude='.superpowers/'
  --exclude='.claude/'
  --exclude='deploy/terraform/.terraform/'
  --exclude='storage/logs/*'
)

log()  { printf '\n\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mwarning:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }

tf() { terraform -chdir="$TF_DIR" "$@"; }

tf_var_args() {
  printf '%s\n' \
    -var "region=$REGION" \
    -var "instance_type=$INSTANCE_TYPE" \
    -var "ssh_public_key_path=$SSH_KEY" \
    -var "operator_cidr=$(my_cidr)" \
    -var "project_tag=$PROJECT_TAG"
}

my_cidr() {
  local ip
  ip="$(curl -fsS https://checkip.amazonaws.com 2>/dev/null | tr -d '[:space:]')" \
    || die "could not determine your public IP (needed for the SSH security group)"
  printf '%s/32\n' "$ip"
}

instance_ip() { tf output -raw public_ip 2>/dev/null; }

require_instance() {
  local ip; ip="$(instance_ip)"
  [ -n "$ip" ] || die "no running instance (empty terraform output). Run './deploy-scanner.sh up' first."
  printf '%s\n' "$ip"
}

preflight() {
  for c in terraform aws ssh rsync curl; do
    command -v "$c" >/dev/null 2>&1 || die "'$c' is not installed or not on PATH."
  done
  local keyfile="${SSH_KEY/#\~/$HOME}"
  [ -f "$keyfile" ] || die "SSH public key not found at '$keyfile' (set SSH_KEY=... to override)."
  aws sts get-caller-identity >/dev/null 2>&1 \
    || die "AWS credentials not found or invalid. Configure the AWS CLI (aws configure / SSO / env vars)."
  local vpc
  vpc="$(aws ec2 describe-vpcs --region "$REGION" \
    --filters Name=isDefault,Values=true \
    --query 'Vpcs[0].VpcId' --output text 2>/dev/null || true)"
  [ -n "$vpc" ] && [ "$vpc" != "None" ] \
    || die "no default VPC in region '$REGION'. This design requires one (it does not create a VPC)."
}

ensure_init() {
  [ -d "$TF_DIR/.terraform" ] || tf init -input=false >/dev/null
}

# Drop any stale key for this IP from the dedicated known_hosts, so a recycled
# public IP (common after rebuild) re-learns under accept-new instead of aborting.
reset_known_host() {
  local ip="$1"
  mkdir -p "$(dirname "$KNOWN_HOSTS")"
  [ -n "$ip" ] && ssh-keygen -R "$ip" -f "$KNOWN_HOSTS" >/dev/null 2>&1 || true
}

wait_for_ssh() {
  local ip="$1" i
  log "Waiting for SSH on $ip"
  for i in $(seq 1 60); do
    # shellcheck disable=SC2086
    if ssh $SSH_OPTS -o ConnectTimeout=5 "${SSH_USER}@${ip}" true 2>/dev/null; then
      return 0
    fi
    sleep 5
  done
  die "timed out waiting for SSH on $ip"
}

remote() {
  local ip="$1"; shift
  # shellcheck disable=SC2086
  ssh $SSH_OPTS "${SSH_USER}@${ip}" "$@"
}

rsync_tree() {
  local ip="$1"
  log "Syncing code to ${ip}:${REMOTE_APP_DIR}"
  # --rsync-path runs the remote rsync under sudo so it can write the www-data-owned
  # app dir. --delete prunes removed files; excluded paths (vendor, .env, DB) are
  # kept on the remote, so dependencies and data survive an update.
  # shellcheck disable=SC2086
  rsync -az --delete "${RSYNC_EXCLUDES[@]}" \
    -e "ssh $SSH_OPTS" --rsync-path="sudo rsync" \
    "$SCRIPT_DIR/" "${SSH_USER}@${ip}:${REMOTE_APP_DIR}/"
}

cmd_up() {
  preflight
  ensure_init
  log "Applying Terraform (region=$REGION type=$INSTANCE_TYPE)"
  mapfile -t vars < <(tf_var_args)
  tf apply -input=false -auto-approve "${vars[@]}"
  local ip; ip="$(instance_ip)"
  [ -n "$ip" ] || die "Terraform did not produce a public IP."
  reset_known_host "$ip"
  wait_for_ssh "$ip"
  log "Waiting for cloud-init to finish (avoids apt lock contention)"
  remote "$ip" "cloud-init status --wait" || true
  rsync_tree "$ip"
  log "Provisioning the instance (this installs PHP 8.4, nginx, migrates, starts services)"
  remote "$ip" "sudo bash ${REMOTE_APP_DIR}/deploy/provision.sh"
  log "Ready."
  printf '  Instance:  %s\n' "$ip"
  printf '  SSH:       ./deploy-scanner.sh ssh\n'
  printf '  Reports:   ./deploy-scanner.sh tunnel   then open http://localhost:8080/preview/scan/<id>\n'
  printf '  Add store: ./deploy-scanner.sh add-store <url> [name]\n'
}

cmd_update() {
  preflight
  ensure_init
  local ip; ip="$(require_instance)"
  log "Checking for infrastructure drift"
  mapfile -t vars < <(tf_var_args)
  set +e
  tf plan -input=false -detailed-exitcode "${vars[@]}" >/dev/null 2>&1
  local rc=$?
  set -e
  if [ "$rc" -eq 2 ]; then
    die "infrastructure changes are pending (edited Terraform, or a newer base AMI). 'update' only pushes code. Run './deploy-scanner.sh rebuild' to apply infra changes and fully patch, or 'up' to apply in place."
  elif [ "$rc" -eq 1 ]; then
    die "terraform plan failed."
  fi
  rsync_tree "$ip"
  log "Applying code update on the instance (composer, migrate, restart workers)"
  remote "$ip" "sudo bash -c 'cd ${REMOTE_APP_DIR} \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction \
    && chown -R www-data:www-data ${REMOTE_APP_DIR} \
    && runuser -u www-data -- php artisan migrate --force \
    && runuser -u www-data -- php artisan optimize:clear \
    && systemctl restart scanner-queue.service \
    && systemctl restart scanner-schedule.timer'"
  log "Update complete (instance IP unchanged: $ip)."
}

cmd_rebuild() { cmd_down; cmd_up; }

cmd_down() {
  ensure_init
  log "Destroying all scanner infrastructure"
  mapfile -t vars < <(tf_var_args_destroy)
  tf destroy -input=false -auto-approve "${vars[@]}"
  log "Destroyed. No scanner resources remain."
}

# operator_cidr is required by the config even for destroy; my_cidr may fail offline,
# so destroy tolerates a placeholder (it changes nothing that matters for teardown).
tf_var_args_destroy() {
  local cidr; cidr="$(my_cidr 2>/dev/null || echo '0.0.0.0/32')"
  printf '%s\n' \
    -var "region=$REGION" \
    -var "instance_type=$INSTANCE_TYPE" \
    -var "ssh_public_key_path=$SSH_KEY" \
    -var "operator_cidr=$cidr" \
    -var "project_tag=$PROJECT_TAG"
}

cmd_ssh() {
  local ip; ip="$(require_instance)"
  # shellcheck disable=SC2086
  exec ssh $SSH_OPTS -t "${SSH_USER}@${ip}"
}

cmd_tunnel() {
  local ip; ip="$(require_instance)"
  log "Tunneling localhost:8080 -> ${ip}:80  (Ctrl-C to stop). Open http://localhost:8080/preview/scan/<id>"
  # shellcheck disable=SC2086
  exec ssh $SSH_OPTS -N -L 8080:127.0.0.1:80 "${SSH_USER}@${ip}"
}

cmd_logs() {
  local ip; ip="$(require_instance)"
  remote "$ip" "sudo journalctl -u scanner-queue -u scanner-schedule -f"
}

cmd_add_store() {
  local url="${1:-}" name="${2:-Scanner target}"
  [ -n "$url" ] || die "usage: ./deploy-scanner.sh add-store <url> [name]"
  local ip; ip="$(require_instance)"
  local php_expr
  php_expr='$s=App\Models\Store::create(["name"=>"'"$name"'","primary_url"=>"'"$url"'"]);'
  php_expr+='$s->settings()->create(["enabled"=>true,"frequency"=>"weekly","next_due_at"=>now()]);'
  php_expr+='echo $s->id.PHP_EOL;'
  log "Creating store for $url"
  # HOME must be a www-data-writable dir or psysh (tinker) refuses to start.
  remote "$ip" "sudo runuser -u www-data -- env HOME=${REMOTE_APP_DIR} php ${REMOTE_APP_DIR}/artisan tinker --execute='${php_expr}'"
}

cmd_scan() {
  local id="${1:-}"
  [ -n "$id" ] || die "usage: ./deploy-scanner.sh scan <store-id>"
  local ip; ip="$(require_instance)"
  remote "$ip" "sudo runuser -u www-data -- php ${REMOTE_APP_DIR}/artisan scanner:scan ${id}"
}

usage() {
  sed -n '3,25p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

main() {
  local verb="${1:-}"; shift || true
  case "$verb" in
    up)        cmd_up "$@" ;;
    update)    cmd_update "$@" ;;
    rebuild)   cmd_rebuild "$@" ;;
    down)      cmd_down "$@" ;;
    ssh)       cmd_ssh "$@" ;;
    tunnel)    cmd_tunnel "$@" ;;
    logs)      cmd_logs "$@" ;;
    add-store) cmd_add_store "$@" ;;
    scan)      cmd_scan "$@" ;;
    ""|-h|--help|help) usage; [ -n "$verb" ] ;;
    *) usage; die "unknown command: $verb" ;;
  esac
}

main "$@"
