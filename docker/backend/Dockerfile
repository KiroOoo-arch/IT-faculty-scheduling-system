# syntax=docker/dockerfile:1
# ITFSS Laravel Backend API (PHP-FPM, production image — SEC-DEPLOY-VAL-01)
# Build context: repository root (.)

FROM composer:2 AS vendor
WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader

FROM php:8.4-fpm-alpine AS runtime

RUN apk add --no-cache \
        fcgi \
        icu-libs \
        libpq \
        libzip \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        libzip-dev \
        postgresql-dev \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        opcache \
        pdo_pgsql \
        pgsql \
        zip \
    && apk del .build-deps

WORKDIR /var/www/html

COPY backend/ ./
COPY --from=vendor /app/vendor ./vendor
COPY docker/backend/entrypoint.sh /usr/local/bin/itfss-api-entrypoint.sh

# Ensure no local environment file or cached dev config enters the image,
# prepare runtime storage/cache directories, and switch to non-root www-data.
RUN rm -f .env .env.testing .env.testing.isolated bootstrap/cache/*.php \
    && mkdir -p \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod 0755 /usr/local/bin/itfss-api-entrypoint.sh

ENV APP_ENV=production \
    APP_DEBUG=false

USER www-data

EXPOSE 9000

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD sh -c 'out="$(SCRIPT_NAME=/index.php SCRIPT_FILENAME=/var/www/html/public/index.php REQUEST_METHOD=GET REQUEST_URI=/up HTTP_ACCEPT=application/json SERVER_NAME=localhost SERVER_PORT=80 cgi-fcgi -bind -connect 127.0.0.1:9000)" && ! printf "%s\n" "$out" | grep -Eqi "^Status:[[:space:]]*[45][0-9]{2}" && printf "%s" "$out" | grep -q "\"status\":\"ok\"" && printf "%s" "$out" | grep -q "\"database\":\"connected\""'

ENTRYPOINT ["/usr/local/bin/itfss-api-entrypoint.sh"]
CMD ["php-fpm", "-F"]
