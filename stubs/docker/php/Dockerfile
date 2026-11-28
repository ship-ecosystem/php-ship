ARG PHP_VERSION=8.5
ARG OCTANE_RUNTIME=fpm
ARG NODE_VERSION=24
ARG SHIP_PHP_BASE=php-base

FROM node:${NODE_VERSION}-alpine AS node

FROM ghcr.io/roadrunner-server/roadrunner:3.2.0@sha256:40ffb13dc9a5801f0430d401bd8c453264e6d86643651c2cdd70340223f3139f AS roadrunner
FROM php:${PHP_VERSION}-fpm-alpine AS php-base

# Standalone RoadRunner selects this base. Octane adds the same binary to the final images below.
FROM php-base AS php-with-roadrunner
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr

FROM ${SHIP_PHP_BASE} AS base
ARG OCTANE_RUNTIME

# Refuses to build on a PHP patch release with known security vulnerabilities, or on an end-of-life
# branch -- see docker/ship/check-php-security-floor.php. PHP_SECURITY_FLOOR is set by the generated
# compose file; empty skips the check.
ARG PHP_VERSION
ARG PHP_SECURITY_FLOOR=""
COPY docker/ship/check-php-security-floor.php /usr/local/share/ship/check-php-security-floor.php
RUN SHIP_BASE_IMAGE="php:${PHP_VERSION}-fpm-alpine" php /usr/local/share/ship/check-php-security-floor.php

# fcgi provides cgi-fcgi, which the production healthcheck uses to ping php-fpm.
#
# pdo_pgsql/pdo_mysql/pcntl/zip/sockets are installed regardless of which database or runtime is
# selected: cheap, and it avoids a build arg per extension. pcntl is needed by Octane and Reverb for
# signal handling, zip by laravel/dusk and the common spreadsheet/archive libraries, sockets by
# RoadRunner and RabbitMQ's php-amqplib. sockets needs the kernel headers to compile, which are
# removed again afterwards.
#
# OPcache is only built when PHP doesn't already have it. The official images ship it enabled on
# PHP < 8.5, and from 8.5 it is compiled into PHP itself, so there is no shared module to build:
# `docker-php-ext-install opcache` fails there with "cp: can't stat 'modules/*'".
RUN apk upgrade --no-cache \
    && apk add --no-cache libpq-dev icu-dev oniguruma-dev libzip-dev fcgi \
    && apk add --no-cache --virtual .build-deps-headers linux-headers \
    && docker-php-ext-install pdo_pgsql pdo_mysql intl mbstring pcntl zip sockets \
    && if ! php -r 'exit(extension_loaded("Zend OPcache") ? 0 : 1);'; then \
        docker-php-ext-install opcache; \
    fi \
    && apk del .build-deps-headers

# php-fpm's ping endpoint, which the production healthchecks use (cgi-fcgi, from the fcgi package
# above, asks it over FastCGI).
COPY docker/ship/php-fpm.conf /usr/local/etc/php-fpm.d/zz-ship.conf

# The installer handles build dependencies and bootstraps PECL when the base image omits it
# (PHP 8.6 and later). Bump the installer version and its checksum together.
ARG INSTALL_PHP_EXTENSIONS_VERSION=2.13.3
ARG INSTALL_PHP_EXTENSIONS_SHA256=d7ecb2087962a272c1d9806069ff6095cd25bf6553d7452db2007db5fa11875f
RUN curl -fsSL "https://github.com/mlocati/docker-php-extension-installer/releases/download/${INSTALL_PHP_EXTENSIONS_VERSION}/install-php-extensions" -o /usr/local/bin/install-php-extensions \
    && echo "${INSTALL_PHP_EXTENSIONS_SHA256}  /usr/local/bin/install-php-extensions" | sha256sum -c - \
    && chmod +x /usr/local/bin/install-php-extensions

# Laravel uses phpredis by default. The standalone and Octane Swoole runtimes both use the
# pinned Swoole extension. OCTANE_RUNTIME is also the build argument for standalone Swoole.
COPY docker/ship/install-ship-extension.sh /usr/local/share/ship/install-ship-extension.sh
ARG REDIS_EXTENSION_VERSION=""
ARG SWOOLE_EXTENSION_VERSION=6.2.6
RUN sh /usr/local/share/ship/install-ship-extension.sh redis "$REDIS_EXTENSION_VERSION"
RUN if [ "$OCTANE_RUNTIME" = "swoole" ]; then \
        apk add --no-cache brotli-libs libstdc++ \
        && apk add --no-cache --virtual .build-deps-swoole $PHPIZE_DEPS linux-headers brotli-dev openssl-dev \
        && MAKE="make -j$(nproc)" pecl install "swoole-${SWOOLE_EXTENSION_VERSION}" \
        && docker-php-ext-enable swoole \
        && apk del .build-deps-swoole; \
    fi

# Extra extensions from ship.json and Composer.
ARG PHP_EXTENSIONS=""
RUN if [ -n "$PHP_EXTENSIONS" ]; then install-php-extensions $PHP_EXTENSIONS; fi

# Copied from the official node image at NODE_VERSION (musl-built, matching this Alpine base),
# since Alpine's own package only carries one Node version. npm is a JS CLI run through node, so
# its install tree comes along and the executable symlinks are recreated.
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Yarn and pnpm, through Corepack: it runs the exact version package.json's packageManager names
# (e.g. "pnpm@12.21.0+sha512..."), downloading it on first use, and refuses another tool in that
# project. Installed with npm at a pinned version rather than copied from the node image, which
# stopped bundling it in Node 25. COREPACK_HOME (the downloaded versions) is writable by whichever
# user runs it (root, hostUser's user, www-data); in development it's a volume, so they're kept
# across rebuilds. Corepack never asks before downloading, since ship's commands may run without
# a terminal, and never writes packageManager on its own (`ship package-manager` does).
ARG COREPACK_VERSION=0.36.0
ENV COREPACK_HOME=/opt/corepack \
    COREPACK_ENABLE_DOWNLOAD_PROMPT=0 \
    COREPACK_ENABLE_AUTO_PIN=0
RUN npm install --global --no-fund --no-audit "corepack@${COREPACK_VERSION}" \
    && corepack enable yarn pnpm \
    && mkdir -p "$COREPACK_HOME" && chmod 1777 "$COREPACK_HOME"

WORKDIR /var/www/html

# ---- dev -------------------------------------------------------------
FROM base AS dev
ARG XDEBUG_EXTENSION_VERSION=""
RUN apk add --no-cache linux-headers $PHPIZE_DEPS \
    && sh /usr/local/share/ship/install-ship-extension.sh xdebug "$XDEBUG_EXTENSION_VERSION"
COPY docker/ship/dev/php.ini /usr/local/etc/php/conf.d/99-ship-dev.ini
COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer
COPY docker/ship/dev/entrypoint.sh /usr/local/bin/ship-entrypoint
RUN chmod +x /usr/local/bin/ship-entrypoint
# The project root is bind-mounted from the host in dev, so its files keep the host's UID/GID,
# which is rarely www-data's. The php-fpm pool therefore runs as root, so it can always write to
# storage/ and bootstrap/cache/ without touching host ownership. Dev only; prod bakes its files
# into the image at a known ownership.
#
# ship.json's hostUser (opt-in) builds this stage with the host's UID/GID instead, so files the
# container writes aren't root-owned on the host. HOST_UID stays 0 unless it's set. An existing
# user/group with the same id is reused, since only the numeric ids matter. php-fpm's master still
# starts as root (see CMD) and drops its workers to this user; the entrypoint drops everything
# else.
ARG HOST_UID=0
ARG HOST_GID=0
# Git lets Composer detect new commits in local path repositories.
RUN apk add --no-cache git su-exec
RUN if [ "$HOST_UID" = "0" ]; then         sed -i 's/^user = .*/user = root/; s/^group = .*/group = root/' /usr/local/etc/php-fpm.d/www.conf;     else         group=$(getent group "$HOST_GID" | cut -d: -f1);         [ -n "$group" ] || { addgroup -g "$HOST_GID" ship && group=ship; };         user=$(getent passwd "$HOST_UID" | cut -d: -f1);         [ -n "$user" ] || { adduser -D -u "$HOST_UID" -G "$group" ship && user=ship; };         mkdir -p /home/ship && chown "$HOST_UID:$HOST_GID" /home/ship;         sed -i "s/^user = .*/user = $user/; s/^group = .*/group = $group/" /usr/local/etc/php-fpm.d/www.conf;     fi
ENTRYPOINT ["/usr/local/bin/ship-entrypoint"]
CMD ["php-fpm", "--allow-to-run-as-root"]

# Add RoadRunner after the dev layers so existing PHP extension layers can be reused.
FROM dev AS dev-octane-roadrunner
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY docker/ship/octane-roadrunner.yaml /usr/local/share/ship/octane-roadrunner.yaml

# ---- builder -----------------------------------------------------------
FROM base AS builder
COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --optimize-autoloader
COPY . .
RUN composer dump-autoload --optimize --no-dev

# ---- assets --------------------------------------------------------------
# Builds the frontend (docker/ship/build-assets.sh) so public/build exists before "prod" and "prod-nginx"
# copy the tree out. Built from "builder" so vendor/ exists in case a build step shells out to
# artisan.
FROM builder AS assets
# .env.production's VITE_* settings as `export` lines (see Ship\Docker\ViteBuildEnv), which Vite
# bakes into the bundle. The .env files themselves are kept out of the build context.
ARG VITE_ENV=""
# The project's package manager (npm, yarn or pnpm), decided by ship (see Ship\Node\PackageManager).
ARG PACKAGE_MANAGER=npm
COPY docker/ship/build-assets.sh /usr/local/bin/ship-build-assets
RUN sh /usr/local/bin/ship-build-assets "$PACKAGE_MANAGER"

# ---- prod --------------------------------------------------------------
FROM base AS prod
COPY docker/ship/prod/php.ini /usr/local/etc/php/conf.d/99-ship-prod.ini
COPY --from=assets /var/www/html /var/www/html
# su-exec lets the entrypoint drop an Octane server or extra process to www-data after its
# root-only steps (see EntrypointScriptBuilder).
RUN apk add --no-cache su-exec
# Generated by `ship build`/`ship release` (see EntrypointScriptBuilder), since its content
# depends on which FrameworkAdapter matches. Runs release commands at container boot, with the
# real env vars, then execs into CMD.
COPY docker/ship/prod/entrypoint.sh /usr/local/bin/ship-entrypoint
RUN chmod +x /usr/local/bin/ship-entrypoint
ENTRYPOINT ["/usr/local/bin/ship-entrypoint"]
CMD ["php-fpm"]

FROM prod AS prod-octane-roadrunner
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY docker/ship/octane-roadrunner.yaml /usr/local/share/ship/octane-roadrunner.yaml

# ---- dev-nginx / prod-nginx ----------------------------------------------
# In the same Dockerfile as the PHP stages so prod-nginx can COPY --from=assets without relying
# on cross-image build ordering.
#
# dev-nginx runs as root for the same reason the dev php-fpm pool does: the tree is bind-mounted
# (or synced by Mutagen) from the host, and nginx's unprivileged workers couldn't read it
# otherwise. prod-nginx keeps nginx's default user.
#
# The signed nginx Alpine repository publishes stable security packages
# before the corresponding multi-platform Docker image is available.
FROM nginx:1.30.7-alpine@sha256:caf4e1e032a20f9c3c5e28fc7f25ffd768ad8677b4975c54193075997b3a97e3 AS nginx-base
RUN apk upgrade --no-cache \
    && apk add --no-cache --repository https://nginx.org/packages/alpine/v3.24/main \
        nginx=1.30.8-r1 nginx-module-acme=1.30.8.0.4.2-r1 nginx-module-geoip=1.30.8-r1 \
        nginx-module-image-filter=1.30.8-r1 nginx-module-njs=1.30.8.1.0.2-r1 nginx-module-xslt=1.30.8-r1

FROM nginx-base AS dev-nginx
COPY docker/ship/nginx/default.conf /etc/nginx/conf.d/default.conf
RUN sed -i 's/^user  *nginx;/user root;/' /etc/nginx/nginx.conf

FROM nginx-base AS prod-nginx
COPY --from=assets /var/www/html/public /var/www/html/public
COPY docker/ship/nginx/default.conf /etc/nginx/conf.d/default.conf

# FrankenPHP (octane-frankenphp) doesn't use this file: it has its own base image and
# Dockerfile.frankenphp, selected by OctaneFrankenPhpService. No Octane runtime uses the *-nginx
# stages, since each serves HTTP itself.
