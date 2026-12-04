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
# ecosystem dumps). The rest — mbstring, openssl, curl, dom — ship with the base.
RUN install-php-extensions pdo_sqlite zip

RUN printf 'memory_limit=512M\n' > "$PHP_INI_DIR/conf.d/99-scanner.ini"

COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build

COPY deploy/docker/entrypoint-app.sh /usr/local/bin/entrypoint-app.sh
COPY deploy/docker/entrypoint-queue.sh /usr/local/bin/entrypoint-queue.sh
COPY deploy/docker/entrypoint-scheduler.sh /usr/local/bin/entrypoint-scheduler.sh
RUN chmod +x /usr/local/bin/entrypoint-*.sh

ENTRYPOINT ["/usr/local/bin/entrypoint-app.sh"]
