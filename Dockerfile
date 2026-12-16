# ---- php dependencies ------------------------------------------------------------
# Installed here so `docker compose up -d --build` genuinely refreshes them. Before this
# the image never ran composer at all: vendor/ is gitignored, so the documented upgrade
# (git pull + up -d --build) pulled a new composer.lock and left the old packages on disk.
# A dependency security fix therefore shipped to git and reached nobody.
#
# Same trap as public/build below — the bind mount hides anything the image puts at
# /var/www/html/vendor, so this is staged at /opt/guidearr/vendor and copied into place by
# the entrypoint.
#
# --ignore-platform-reqs: this stage is the composer image, which has no gd/intl/pcntl.
# Nothing is resolved here — composer.lock pins every version — so the check is noise.
FROM composer:2 AS deps
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --prefer-dist --optimize-autoloader \
      --no-dev --no-scripts --ignore-platform-reqs \
 && sha256sum composer.lock | cut -d' ' -f1 > vendor/.guidearr-lock

# ---- frontend assets -------------------------------------------------------------
# Built here so `docker compose up -d --build` genuinely refreshes them. They cannot just
# be left at public/build in the image: compose bind-mounts ./ over /var/www/html, which
# hides anything the image put there. They are staged at /opt/guidearr/build and copied
# into place by the entrypoint.
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
# Tailwind scans these — see the @source lines in resources/css/app.css. flux.css is
# imported outright, so a missing copy fails the build rather than silently losing styles.
COPY --from=deps /app/vendor/livewire/flux/dist/flux.css ./vendor/livewire/flux/dist/flux.css
COPY --from=deps /app/vendor/livewire/flux/stubs ./vendor/livewire/flux/stubs
COPY --from=deps /app/vendor/laravel/framework/src/Illuminate/Pagination/resources/views \
     ./vendor/laravel/framework/src/Illuminate/Pagination/resources/views
# The bunny() font plugin fetches the webfonts, so this stage needs network access.
RUN npm run build

# ---- application -----------------------------------------------------------------
# PINNED to a patch release, not the floating php:8.4-fpm-alpine. A floating tag is only
# re-fetched with `--pull`, so `docker compose up -d --build` on an install that already had
# the old base cached rebuilt on it and kept a vulnerable PHP. A pinned tag the host does not
# have yet is always fetched. 8.4.27 is the php2shell fix (CVE-2026-109618 / -109619).
# Bump it for each PHP security release; PhpBaseImageTest refuses anything older.
FROM php:8.4.28-fpm-alpine
ENV COMPOSER_ALLOW_SUPERUSER=1
# gd (with png/jpeg/webp) is used to downscale uploaded branding images — an operator's
# 4000px logo would otherwise be served at full size to every visitor. No freetype: nothing
# renders text into an image.
# `apk upgrade` first: the official image is rebuilt only now and then, so its Alpine layer lags
# the distro's own security fixes (2026-11-26: libxml2 three releases behind, one rated high, and
# PHP parses provider-supplied XMLTV with it). Pulling the base again would not help; this does.
# Docker caches this layer until the line changes, so move the date to pick up newer Alpine fixes.
RUN echo 'alpine packages as of 2026-12-16' \
 && apk upgrade --no-cache \
 && apk add --no-cache git unzip libzip-dev icu-dev oniguruma-dev linux-headers \
      libpng-dev libjpeg-turbo-dev libwebp-dev $PHPIZE_DEPS \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install pdo_mysql mbstring bcmath zip intl opcache pcntl gd \
 && apk del $PHPIZE_DEPS
# The base image ships no php.ini, so PHP would otherwise run on compiled-in defaults
# (2M uploads) that contradict both nginx and the app's own validation.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-guidearr.ini
# Pool size. Named zz- so it loads after the image's www.conf and wins.
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-guidearr.conf
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=deps /app/vendor /opt/guidearr/vendor
COPY --from=assets /app/public/build /opt/guidearr/build
COPY docker/entrypoint.sh /usr/local/bin/guidearr-entrypoint
RUN chmod +x /usr/local/bin/guidearr-entrypoint
WORKDIR /var/www/html
ENTRYPOINT ["guidearr-entrypoint"]
CMD ["php-fpm"]
