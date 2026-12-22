# syntax=docker/dockerfile:1
# ZAMCOPS production image. Build from the repository root:
#   docker build -f deploy/Dockerfile -t zamcops .
# See docs/zamcops/GOING-ONLINE.md.

FROM dunglas/frankenphp:1-php8.4-bookworm AS base
RUN install-php-extensions bcmath gd intl opcache pcntl pdo_pgsql soap sockets xsl zip
WORKDIR /app

FROM base AS vendor
RUN apt-get update && apt-get install -y --no-install-recommends git unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 SOLIDINVOICE_ENV=prod SOLIDINVOICE_DEBUG=0
COPY . .
RUN composer install --no-dev --classmap-authoritative --no-interaction --no-progress

FROM node:22-bookworm-slim AS assets
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates git && rm -rf /var/lib/apt/lists/*
COPY --from=oven/bun:1 /usr/local/bin/bun /usr/local/bin/bun
WORKDIR /app
COPY --from=vendor /app .
RUN bun install --frozen-lockfile && bun run build && rm -rf node_modules .env

FROM base
ENV APP_PATH=/app \
    SOLIDINVOICE_ENV=prod \
    SOLIDINVOICE_DEBUG=0 \
    SOLIDINVOICE_DOCKER=true \
    SOLIDINVOICE_CONFIG_DIR=/data/app \
    XDG_DATA_HOME=/data/caddy \
    XDG_CONFIG_HOME=/data/caddy
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=512M\nupload_max_filesize=16M\npost_max_size=20M\nexpose_php=Off\nopcache.memory_consumption=256\nopcache.max_accelerated_files=40000\n' > "$PHP_INI_DIR/conf.d/zamcops.ini"
COPY --from=assets --chown=www-data:www-data /app /app
COPY deploy/entrypoint.sh /usr/local/bin/zamcops-entrypoint
RUN chmod +x /usr/local/bin/zamcops-entrypoint
EXPOSE 80 443
HEALTHCHECK --start-period=120s --interval=30s CMD curl -fsS -o /dev/null "http://127.0.0.1:${PORT:-80}/health"
ENTRYPOINT ["zamcops-entrypoint"]
