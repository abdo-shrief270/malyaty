# Laravel API image. `dev` is the local stack (compose.yaml at the repo root): the code is
# mounted and `php artisan serve` reloads per request. `prod` is the production image: FrankenPHP serves public/ on
# :8080 behind the edge Caddy; the same image runs Horizon and the scheduler with another command.
FROM php:8.5-cli-bookworm AS dev

# install-php-extensions (also used by the prod image) builds the extensions, redis included.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y --no-install-recommends git unzip \
 && install-php-extensions pdo_pgsql intl zip pcntl bcmath redis gd \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# Makes the PDFs (Kernel\Pdf\PdfRenderer).
COPY docker/install-typst.sh /tmp/
RUN apt-get update && apt-get install -y --no-install-recommends curl xz-utils && rm -rf /var/lib/apt/lists/* && sh /tmp/install-typst.sh

WORKDIR /app
COPY docker/php.dev.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/entrypoint.dev.sh /usr/local/bin/entrypoint
ENTRYPOINT ["entrypoint"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]

FROM dunglas/frankenphp:1-php8.5-bookworm AS prod

RUN install-php-extensions pdo_pgsql intl zip pcntl bcmath redis opcache exif gd \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.prod.ini "$PHP_INI_DIR/conf.d/zz-malyaty.ini"
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/install-typst.sh /tmp/
RUN apt-get update && apt-get install -y --no-install-recommends curl xz-utils && rm -rf /var/lib/apt/lists/* && sh /tmp/install-typst.sh

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --no-progress
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
 && rm -f /usr/local/bin/composer \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy

# A PHP thread is busy while a request body arrives, so a few phones uploading on slow lines would take every thread of the
# default (two per CPU) and stop the API for everybody. More are started when needed, up to this number.
ENV FRANKENPHP_CONFIG="max_threads 40"
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr SERVER_NAME=:8080
COPY docker/entrypoint.prod.sh /usr/local/bin/entrypoint
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD php -r "exit(@file_get_contents('http://127.0.0.1:8080/up') === false ? 1 : 0);"
ENTRYPOINT ["entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
