#!/usr/bin/env bash
#
# deploy-scanner.sh — one-command lifecycle for the dockerized JROX Scanner on a
# disposable AWS EC2 instance. Terraform owns the infrastructure; cloud-init +
# provision.sh install Docker and bring up the compose stack (Caddy edge on 443
# → FrankenPHP app + queue worker + scheduler, SQLite on a volume).
#
#   ./deploy-scanner.sh cert       generate the operator secrets (cert + stack env)
#   ./deploy-scanner.sh up         first-time create + provision (runs cert if needed)
#   ./deploy-scanner.sh update     push local code, rebuild the app image, restart
#   ./deploy-scanner.sh rebuild    in-VM full rebuild: wipe data + pull-patch images
#   ./deploy-scanner.sh down       destroy the instance (back to zero)
#   ./deploy-scanner.sh ssh        shell on the instance
#   ./deploy-scanner.sh tunnel     forward localhost:8443 -> edge 443
#   ./deploy-scanner.sh logs       tail the stack logs (app, queue, scheduler, caddy)
#   ./deploy-scanner.sh add-store <url> [name]   create a store, enrolled in scheduling
#   ./deploy-scanner.sh scan <store-id>          run an on-demand scan
#
# Config via env (all optional):
#   REGION (us-east-1)  INSTANCE_TYPE (t3.small)  SSH_KEY (~/.ssh/id_ed25519.pub)
#   PROJECT_TAG (jrox-scanner)  SCANNER_SECRETS_DIR (deploy/secrets)
#   SCANNER_BASIC_AUTH_USER (operator)  SCANNER_BASIC_AUTH_PASSWORD (prompted)

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TF_DIR="$SCRIPT_DIR/deploy/terraform"
REMOTE_APP_DIR=/opt/scanner
SSH_USER=ubuntu

REGION="${REGION:-us-east-1}"
INSTANCE_TYPE="${INSTANCE_TYPE:-t3.small}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/id_ed25519.pub}"
PROJECT_TAG="${PROJECT_TAG:-jrox-scanner}"

SECRETS_DIR="${SCANNER_SECRETS_DIR:-$SCRIPT_DIR/deploy/secrets}"
CADDY_TMPL="$SCRIPT_DIR/deploy/docker/Caddyfile.tmpl"
ENV_TMPL="$SCRIPT_DIR/deploy/env.scanner.tmpl"

# Host-key handling for a disposable box with a recycled, ever-changing IP:
# verification stays ON (accept-new = TOFU) but in a DEDICATED known_hosts file,
# so the operator's real ~/.ssh/known_hosts is never touched. up clears the
# stale entry for the instance's IP first, so a recycled IP re-learns cleanly.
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

tf_var_args_destroy() {
  local cidr; cidr="$(my_cidr 2>/dev/null || echo '0.0.0.0/32')"
  printf '%s\n' \
    -var "region=$REGION" \
    -var "instance_type=$INSTANCE_TYPE" \
    -var "ssh_public_key_path=$SSH_KEY" \
    -var "operator_cidr=$cidr" \
    -var "project_tag=$PROJECT_TAG"
}

my_cidr() {
  local ip
  ip="$(curl -fsS https://checkip.amazonaws.com 2>/dev/null | tr -d '[:space:]')" \
    || die "could not determine your public IP (needed for the security group)"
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

ensure_init() { [ -d "$TF_DIR/.terraform" ] || tf init -input=false >/dev/null; }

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
    ssh $SSH_OPTS -o ConnectTimeout=5 "${SSH_USER}@${ip}" true 2>/dev/null && return 0
    sleep 5
  done
  die "timed out waiting for SSH on $ip"
}

remote() {
  local ip="$1"; shift
  # shellcheck disable=SC2086
  ssh $SSH_OPTS "${SSH_USER}@${ip}" "$@"
}

# All stack commands on the box run compose from the project dir with the
# operator-held stack env; `sudo` because the ubuntu user isn't in the docker
# group. secrets/Caddyfile and ./secrets (cert) match the compose defaults.
rcompose() {
  local ip="$1"; shift
  remote "$ip" "cd $REMOTE_APP_DIR/deploy && sudo env SCANNER_STACK_ENV=secrets/scanner.env docker compose $*"
}

rsync_tree() {
  local ip="$1"
  log "Syncing code + secrets to ${ip}:${REMOTE_APP_DIR}"
  # --rsync-path runs the remote rsync under sudo so it can write /opt/scanner.
  # --delete prunes removed files; excluded paths (vendor, .env, *.sqlite) are
  # kept on the remote. deploy/secrets IS synced (the stack needs the cert + env).
  # shellcheck disable=SC2086
  rsync -az --delete "${RSYNC_EXCLUDES[@]}" \
    -e "ssh $SSH_OPTS" --rsync-path="sudo rsync" \
    "$SCRIPT_DIR/" "${SSH_USER}@${ip}:${REMOTE_APP_DIR}/"
}

# ---------------------------------------------------------------------------
# cert: generate the operator-held secrets locally (idempotent). scanner.env
# carries a STABLE APP_KEY and the basic-auth bcrypt hash — generated once and
# never overwritten, so data encrypted/signed with the key survives rebuilds.
# ---------------------------------------------------------------------------
set_kv() { # file KEY VALUE  (replace KEY=... line, or append)
  local f="$1" k="$2" v="$3"
  awk -v k="$k" -v v="$v" '
    BEGIN{FS=OFS="="}
    $1==k {print k"="v; done=1; next}
    {print}
    END{if(!done) print k"="v}' "$f" > "$f.tmp" && mv "$f.tmp" "$f"
}

render_caddyfile() {
  local user hash
  user="$(grep '^SCANNER_BASIC_AUTH_USER=' "$SECRETS_DIR/scanner.env" | cut -d= -f2-)"
  hash="$(grep '^SCANNER_BASIC_AUTH_HASH=' "$SECRETS_DIR/scanner.env" | cut -d= -f2-)"
  sed -e "s|__BASIC_AUTH_USER__|$user|" -e "s|__BASIC_AUTH_HASH__|$hash|" \
    "$CADDY_TMPL" > "$SECRETS_DIR/Caddyfile"
}

cmd_cert() {
  command -v openssl >/dev/null 2>&1 || die "'openssl' is required to generate the cert."
  command -v docker  >/dev/null 2>&1 || die "'docker' is required to hash the basic-auth password."
  mkdir -p "$SECRETS_DIR"

  if [ ! -f "$SECRETS_DIR/scanner.env" ]; then
    local user pass hash key
    user="${SCANNER_BASIC_AUTH_USER:-operator}"
    pass="${SCANNER_BASIC_AUTH_PASSWORD:-}"
    if [ -z "$pass" ]; then
      read -rsp "Set a basic-auth password for user '$user': " pass; echo
      [ -n "$pass" ] || die "password cannot be empty."
    fi
    log "Generating scanner.env (stable APP_KEY + basic-auth hash)"
    hash="$(docker run --rm caddy:2 caddy hash-password --plaintext "$pass")"
    key="base64:$(openssl rand -base64 32)"
    cp "$ENV_TMPL" "$SECRETS_DIR/scanner.env"
    set_kv "$SECRETS_DIR/scanner.env" APP_KEY "$key"
    set_kv "$SECRETS_DIR/scanner.env" SCANNER_BASIC_AUTH_USER "$user"
    set_kv "$SECRETS_DIR/scanner.env" SCANNER_BASIC_AUTH_HASH "$hash"
  else
    log "scanner.env already present — keeping the existing APP_KEY and hash"
  fi

  if [ ! -f "$SECRETS_DIR/scanner.crt" ] || [ ! -f "$SECRETS_DIR/scanner.key" ]; then
    log "Generating self-signed cert for scanner.local (10y)"
    openssl req -x509 -newkey rsa:2048 -nodes \
      -keyout "$SECRETS_DIR/scanner.key" -out "$SECRETS_DIR/scanner.crt" \
      -subj "/CN=scanner.local" -addext "subjectAltName=DNS:scanner.local" -days 3650 >/dev/null 2>&1
  else
    log "scanner.{crt,key} already present — keeping the existing cert"
  fi

  render_caddyfile
  log "Secrets ready in $SECRETS_DIR (cert, stack env, rendered Caddyfile)."
}

ensure_secrets() {
  [ -f "$SECRETS_DIR/scanner.env" ] && [ -f "$SECRETS_DIR/scanner.crt" ] && return 0
  log "No secrets yet — generating them first"
  cmd_cert
}

# ---------------------------------------------------------------------------
cmd_up() {
  preflight
  ensure_secrets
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
  log "Provisioning (Docker + swap + compose up --build)"
  remote "$ip" "sudo bash ${REMOTE_APP_DIR}/deploy/provision.sh"
  print_ready "$ip"
}

print_ready() {
  local ip="$1" user
  user="$(grep '^SCANNER_BASIC_AUTH_USER=' "$SECRETS_DIR/scanner.env" 2>/dev/null | cut -d= -f2- || echo operator)"
  log "Ready."
  cat <<EOF
  Instance IP:   $ip
  Add to hosts:  echo "$ip scanner.local" | sudo tee -a /etc/hosts
  Browse:        https://scanner.local      (basic-auth user: $user)
  Trust cert:    your browser will warn once (self-signed) — accept it, or import
                 $SECRETS_DIR/scanner.crt into your OS/browser trust store.
  SSH:           ./deploy-scanner.sh ssh
  Add a store:   ./deploy-scanner.sh add-store <url> [name]
EOF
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
    die "infrastructure changes are pending (edited Terraform, or a newer base AMI). 'update' only pushes code. Run './deploy-scanner.sh rebuild' for an in-VM full rebuild, or 'down' then 'up' to re-provision."
  elif [ "$rc" -eq 1 ]; then
    die "terraform plan failed."
  fi
  rsync_tree "$ip"
  log "Rebuilding the app image and recreating the stack"
  # Build the new app image, then recreate the WHOLE stack: recreating only
  # `app` leaves Caddy proxying the old container IP, so the edge 502s until it
  # re-resolves. Migrations run in the app entrypoint on (re)create.
  rcompose "$ip" build app
  rcompose "$ip" up -d --force-recreate
  log "Update complete (instance IP unchanged: $ip). Data volumes preserved."
}

cmd_rebuild() {
  preflight
  ensure_init
  local ip; ip="$(require_instance)"
  rsync_tree "$ip"
  warn "rebuild WIPES the scanner data volume (SQLite DB + queue/cache/sessions)."
  log "In-VM full rebuild: down -v (wipe data) → build --pull (patch base images) → up"
  rcompose "$ip" down -v
  rcompose "$ip" build --pull
  rcompose "$ip" up -d
  log "Rebuild complete (instance IP unchanged: $ip). Fresh DB, fully patched stack."
}

cmd_down() {
  ensure_init
  local ip; ip="$(instance_ip || true)"
  if [ -n "$ip" ]; then
    log "Stopping the stack and wiping its volumes (best-effort)"
    rcompose "$ip" down -v || warn "could not reach the box to stop the stack; destroying anyway."
  fi
  log "Destroying all scanner infrastructure"
  mapfile -t vars < <(tf_var_args_destroy)
  tf destroy -input=false -auto-approve "${vars[@]}"
  log "Destroyed. No scanner resources remain."
}

cmd_ssh() {
  local ip; ip="$(require_instance)"
  # shellcheck disable=SC2086
  exec ssh $SSH_OPTS -t "${SSH_USER}@${ip}"
}

cmd_tunnel() {
  local ip; ip="$(require_instance)"
  log "Tunneling localhost:8443 -> edge 443 on ${ip} (Ctrl-C to stop)."
  printf '  Add "127.0.0.1 scanner.local" to /etc/hosts, then open https://scanner.local:8443\n'
  # shellcheck disable=SC2086
  exec ssh $SSH_OPTS -N -L 8443:127.0.0.1:443 "${SSH_USER}@${ip}"
}

cmd_logs() {
  local ip; ip="$(require_instance)"
  rcompose "$ip" logs -f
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
  # HOME must be writable or psysh (tinker) refuses to start.
  rcompose "$ip" "exec -T -e HOME=/tmp app php artisan tinker --execute='${php_expr}'"
}

cmd_scan() {
  local id="${1:-}"
  [ -n "$id" ] || die "usage: ./deploy-scanner.sh scan <store-id>"
  local ip; ip="$(require_instance)"
  rcompose "$ip" "exec -T app php artisan scanner:scan ${id}"
}

usage() { sed -n '3,26p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

main() {
  local verb="${1:-}"; shift || true
  case "$verb" in
    cert)      cmd_cert "$@" ;;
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
