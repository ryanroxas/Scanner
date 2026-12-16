# Multi-stage image for the JROX Scanner.
#   assets  — compile Vite/Tailwind (Node), no Node in the final image
#   vendor  — composer install --no-dev
#   runtime — FrankenPHP (PHP 8.4), classic per-request serving (no Octane)

# --- assets ---------------------------------------------------------------
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm install --no-audit --no-fund
COPY vite.config.js ./
COPY resources resources
COPY public public
RUN npm run build

# --- vendor ---------------------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev

# --- runtime --------------------------------------------------------------
FROM dunglas/frankenphp:php8.4 AS runtime
WORKDIR /app

# SQLite PDO driver + zip (ZipArchive, used by the OSV advisory sync to unpack
# ecosystem dumps) + pcntl (the queue worker's SIGALRM job timeout — without it
# ScanSiteJob::$timeout / queue:work --timeout are silently ignored). The rest —
# mbstring, openssl, curl, dom — ship with the base.
RUN install-php-extensions pdo_sqlite zip pcntl

RUN printf 'memory_limit=512M\n' > "$PHP_INI_DIR/conf.d/99-scanner.ini"

# git: shallow-clones site repositories for code scanning.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Trivy: pinned release, verified against sha256 values hard-coded here (taken
# from the release's checksums.txt and cross-checked against the downloaded
# tarballs) — never against a checksums file fetched at build time. To bump:
# update all three ARGs from the new release's trivy_<ver>_checksums.txt, and
# check https://github.com/aquasecurity/trivy/security/advisories first
# (v0.69.4 was a compromised release).
ARG TRIVY_VERSION=0.77.0
ARG TRIVY_SHA256_AMD64=c9504e6ff8184b91e8e7266c84ad8538f76347f1e5488e07cb083855883cd9a6
ARG TRIVY_SHA256_ARM64=fd74c0251b136a68532f1cdbe38c3a52c2da1b4f11b0b81f643babfbc36ca595
ARG TARGETARCH
RUN set -eu; \
    arch="${TARGETARCH:-$(dpkg --print-architecture)}"; \
    case "$arch" in \
      amd64) asset=Linux-64bit; sum="$TRIVY_SHA256_AMD64" ;; \
      arm64) asset=Linux-ARM64; sum="$TRIVY_SHA256_ARM64" ;; \
      *) echo "unsupported architecture for Trivy: $arch" >&2; exit 1 ;; \
    esac; \
    tarball="trivy_${TRIVY_VERSION}_${asset}.tar.gz"; \
    curl -fsSL --proto '=https' -o "/tmp/$tarball" \
      "https://github.com/aquasecurity/trivy/releases/download/v${TRIVY_VERSION}/$tarball"; \
    echo "$sum  /tmp/$tarball" | sha256sum -c -; \
    tar -xzf "/tmp/$tarball" -C /usr/local/bin trivy; \
    rm -f "/tmp/$tarball"; \
    trivy --version

COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build

COPY deploy/docker/entrypoint-app.sh /usr/local/bin/entrypoint-app.sh
COPY deploy/docker/entrypoint-queue.sh /usr/local/bin/entrypoint-queue.sh
COPY deploy/docker/entrypoint-scheduler.sh /usr/local/bin/entrypoint-scheduler.sh
RUN chmod +x /usr/local/bin/entrypoint-*.sh

ENTRYPOINT ["/usr/local/bin/entrypoint-app.sh"]
