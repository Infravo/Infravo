# syntax=docker/dockerfile:1.7
#
# Infravo production images:
#   --target app  PHP-FPM with the application (roles: fpm, queue, scheduler)
#   --target web  nginx with the static files; forwards PHP requests to "app"
#   --target updater  helper service for updates from the interface (Docker socket, no port)
# Build: docker build -f docker/Dockerfile --target app --build-arg INFRAVO_VERSION=1.0.0 -t infravo:1.0.0 .

FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts --ignore-platform-reqs

FROM --platform=$BUILDPLATFORM node:26-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=vendor /app /app
RUN npm run build

FROM php:8.6-fpm-trixie AS app
ARG INFRAVO_VERSION=dev
ENV INFRAVO_VERSION=${INFRAVO_VERSION} \
    APP_ENV=production \
    APP_DEBUG=false \
    VIEW_COMPILED_PATH=/var/www/html/bootstrap/cache/views

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
# The base image is not rebuilt for every Debian security fix; pick up patched packages at build time.
RUN install-php-extensions bcmath exif gd intl ldap opcache pcntl pdo_mysql redis sodium zip \
    && apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends libfcgi-bin \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/90-infravo.ini"
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-infravo.conf
COPY docker/entrypoint.sh /usr/local/bin/infravo-entrypoint

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

RUN chmod +x /usr/local/bin/infravo-entrypoint \
    && rm -f /usr/local/etc/php-fpm.d/zz-docker.conf \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache/views \
    && php artisan filament:assets \
    && php artisan view:cache && php artisan event:cache \
    && echo "${INFRAVO_VERSION}" > /var/www/html/VERSION \
    && chown -R www-data:www-data storage bootstrap/cache public \
    && rm -rf .git tests

USER www-data
EXPOSE 9000
VOLUME ["/var/www/html/storage"]
HEALTHCHECK --interval=15s --timeout=5s --retries=6 --start-period=40s \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong || exit 1
ENTRYPOINT ["infravo-entrypoint"]
CMD ["fpm"]

# Updater: runs jobs from the interface (check, update, back up, roll back) with the infravo CLI. The only container with the Docker socket.
FROM docker:29-cli AS updater
ARG INFRAVO_VERSION=dev
# cosign checks the release signature before an update (without it the updater only checks the checksums).
RUN apk upgrade --no-cache && apk add --no-cache bash curl openssl coreutils findutils tar gzip cosign
COPY cli/infravo /usr/local/bin/infravo
RUN sed -i "s/__CLI_VERSION__/${INFRAVO_VERSION}/" /usr/local/bin/infravo && chmod +x /usr/local/bin/infravo && bash -n /usr/local/bin/infravo
ENTRYPOINT ["infravo", "__updater"]

FROM nginxinc/nginx-unprivileged:1.31-alpine AS web
# The base image is not rebuilt for every Alpine fix; pick up patched packages at build time. The version argument makes
# every release run the upgrade again instead of reusing a cached layer.
ARG INFRAVO_VERSION=dev
USER root
RUN apk upgrade --no-cache
USER 101
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=5s --retries=6 --start-period=20s CMD wget -q -O /dev/null http://127.0.0.1:8080/up || exit 1
