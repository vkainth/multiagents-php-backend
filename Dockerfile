# syntax=docker/dockerfile:1
# ----------------------------------------------------------------------------
# Pixilink multi-agent backend (website.pixilink.com + the internal API that the
# sswr Next.js sites call) — production image for Coolify.
#
# Same recipe as the bccondosandhomes.com image (this repo is a fork of it):
# Laravel 12 / PHP 8.3, nginx + php-fpm under supervisor, listening on :8080.
# The scheduler runs from the same image with CMD /usr/local/bin/scheduler.
# Runtime data: storage/ is a volume (agent uploads in storage/app/public).
# ----------------------------------------------------------------------------

FROM composer:2 AS composer

FROM php:8.3-fpm-bookworm AS app

# grpc/protobuf: google/cloud-firestore (kreait/laravel-firebase). Slow to compile.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/bin/
RUN install-php-extensions \
        bcmath \
        exif \
        gd \
        gmp \
        intl \
        mysqli \
        pdo_mysql \
        soap \
        sockets \
        zip \
        opcache \
        pcntl \
        grpc \
        protobuf \
    && apt-get update \
    && apt-get install -y --no-install-recommends nginx supervisor \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php-prod.ini       /usr/local/etc/php/conf.d/zz-prod.ini
COPY docker/php-fpm-pool.conf  /usr/local/etc/php-fpm.d/zz-pool.conf
COPY docker/nginx.conf         /etc/nginx/sites-enabled/default
COPY docker/supervisord.conf   /etc/supervisor/conf.d/app.conf

# Composer dependencies first (cached layer).
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev --no-scripts --no-autoloader \
        --prefer-dist --no-interaction --no-progress

COPY . .

RUN composer dump-autoload --optimize --no-dev --no-scripts \
    && mkdir -p storage/app/public storage/framework/cache storage/framework/sessions \
                storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    # Validate the nginx config at build time (a bad directive fails the build).
    && nginx -t
# package:discover is not run here: the env (APP_KEY, DB) only exists at runtime.

COPY docker/entrypoint.sh /usr/local/bin/entrypoint
COPY docker/scheduler.sh  /usr/local/bin/scheduler
RUN chmod +x /usr/local/bin/entrypoint /usr/local/bin/scheduler

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/entrypoint"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/supervisord.conf"]
