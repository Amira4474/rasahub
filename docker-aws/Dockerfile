# syntax=docker/dockerfile:1
#
# RasaHub production images. Built by docker-aws/compose.yml with the
# repository root as the build context:
#
#   cd docker-aws && docker compose build
#
# What goes into the build context is limited by Dockerfile.dockerignore,
# next to this file (never .env files, .git, vendor/ or node_modules/).
#
# Stages:
#   base    PHP-FPM runtime with the extensions RasaHub needs
#   vendor  Composer dependencies (no dev packages) and Filament's assets
#   assets  Vite production build (npm ci && npm run build)
#   app     final PHP-FPM image: code, vendor/, public/build, non-root user
#   web     final Nginx image: a copy of public/ to serve static files from
#
# The versions match docker-local/ so that production runs what was tested.

ARG PHP_IMAGE=php:8.5.11-fpm-trixie
ARG NODE_IMAGE=node:24.21.0-trixie-slim
ARG NGINX_IMAGE=nginx:1.30.5-alpine
ARG COMPOSER_IMAGE=composer:2.10.3

FROM ${COMPOSER_IMAGE} AS composer

# --------------------------------------------------------------------------
# base: PHP runtime
# --------------------------------------------------------------------------
FROM ${PHP_IMAGE} AS base

# The same extensions as docker-local/php/Dockerfile. OPcache is built into
# PHP 8.5. The -dev packages are needed only to compile the extensions: they
# are removed afterwards, keeping the shared libraries the extensions link to
# (the method the official PHP images use).
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu-dev \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libwebp-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql intl bcmath zip gd exif pcntl; \
    apt-mark auto '.*' > /dev/null; \
    [ -z "$savedAptMark" ] || apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -r 'foreach (["pdo_mysql", "intl", "bcmath", "zip", "gd", "exif", "pcntl", "mbstring", "Zend OPcache"] as $e) { if (! extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(1); } }'

# Production PHP settings: PHP's own production defaults, then RasaHub's.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker-aws/php/php.ini "$PHP_INI_DIR/conf.d/zz-rasahub.ini"
COPY docker-aws/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-rasahub.conf

# The unprivileged user PHP-FPM and artisan run as. It owns only storage/ and
# bootstrap/cache/; the code itself stays owned by root and read-only to it.
RUN groupadd --gid 1000 rasahub \
    && useradd --uid 1000 --gid 1000 --no-create-home --home-dir /var/www/html --shell /usr/sbin/nologin rasahub

WORKDIR /var/www/html

# --------------------------------------------------------------------------
# vendor: Composer dependencies
# --------------------------------------------------------------------------
FROM base AS vendor

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

# Dependencies first, so this layer is reused while composer.lock is unchanged.
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-progress --no-scripts --no-autoloader

COPY . .

# dump-autoload runs the post-autoload-dump scripts: package:discover and
# filament:upgrade, which publishes Filament's CSS, JS and fonts into
# public/. No database exists at build time, so the cache store is set to
# "array" for these commands only. storage/ is not in the build context, and
# filament:upgrade runs view:clear, which fails if storage/framework/views
# does not exist, so the folders are created first.
RUN mkdir -p storage/framework/views storage/framework/cache/data storage/logs \
    && CACHE_STORE=array SESSION_DRIVER=array \
        composer dump-autoload --no-dev --optimize \
    && test -d public/js/filament \
    && test -d public/css/filament

# --------------------------------------------------------------------------
# assets: Vite production build
# --------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS assets

WORKDIR /var/www/html

COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund

# The whole source tree, plus vendor/: Tailwind scans the application's views
# and classes, and resources/css/app.css names views inside vendor/.
COPY --from=vendor /var/www/html /var/www/html

# Needs internet access: the font plugin in vite.config.js downloads the
# fonts it bundles.
RUN npm run build \
    && test -f public/build/manifest.json

# --------------------------------------------------------------------------
# app: the PHP-FPM image that runs RasaHub
# --------------------------------------------------------------------------
FROM base AS app

COPY --from=vendor /var/www/html /var/www/html
COPY --from=assets /var/www/html/public/build /var/www/html/public/build

COPY docker-aws/php/entrypoint.sh /usr/local/bin/rasahub-entrypoint

# - public/hot must never exist in production: Laravel would then load assets
#   from a Vite dev server.
# - public/storage points at uploaded files. It is relative, so the same link
#   works in the web image, where the uploads volume is mounted at the same
#   path.
# - storage/ is replaced by volumes at runtime; the folders created here are
#   what those volumes start with the first time.
RUN set -eux; \
    chmod 0755 /usr/local/bin/rasahub-entrypoint; \
    rm -rf docker-aws public/hot public/storage; \
    ln -s ../storage/app/public public/storage; \
    mkdir -p \
        storage/app/public \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache; \
    chown -R rasahub:rasahub storage bootstrap/cache

USER rasahub

ENTRYPOINT ["rasahub-entrypoint"]
CMD ["php-fpm"]

EXPOSE 9000

# --------------------------------------------------------------------------
# web: Nginx with a copy of public/
# --------------------------------------------------------------------------
# Nginx serves built assets and Filament's files itself, and needs public/
# at the same path as the app container so the script path it sends to
# PHP-FPM is right. The site configuration is mounted from
# docker-aws/nginx/templates at runtime.
FROM ${NGINX_IMAGE} AS web

COPY --from=app /var/www/html/public /var/www/html/public
