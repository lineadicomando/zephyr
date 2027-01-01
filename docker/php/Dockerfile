# syntax=docker/dockerfile:1

# Stage 1: build frontend assets
FROM docker.io/library/node:22-alpine AS assets
WORKDIR /build
COPY package*.json ./
RUN npm ci --ignore-scripts
COPY . .
RUN npm run build

# Stage 2: PHP-FPM runtime
FROM docker.io/library/php:8.5-fpm-alpine

RUN <<EOF
set -e
apk add --no-cache \
    bash \
    mariadb-client \
    mariadb-connector-c \
    rsync \
    netcat-openbsd \
    libpng-dev \
    libzip-dev \
    oniguruma-dev \
    icu-dev \
    freetype-dev \
    libjpeg-turbo-dev \
    libwebp-dev
# Build tools for the extensions, removed once they are compiled
apk add --no-cache --virtual .build-deps $PHPIZE_DEPS openssl-dev
docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp
# FTPS for the external copies of the backups
docker-php-ext-configure ftp --with-ftp-ssl
# OPcache is built into PHP since 8.5
docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip intl ftp
pecl install redis
docker-php-ext-enable redis
apk del .build-deps
rm -rf /tmp/pear
# Backups dump the database with these tools: fail the build if they are missing
# (caching_sha2_password is the default authentication plugin of MySQL 8)
mariadb-dump --version
mysqldump --version
test -f /usr/lib/mariadb/plugin/caching_sha2_password.so
EOF

COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN <<EOF
# phpoffice/phpspreadsheet 1.30.x (required by maatwebsite/excel) caps PHP
# below 8.5, where it works: ignore only the upper bound of the PHP version
composer install \
    --no-dev \
    --no-scripts \
    --no-autoloader \
    --prefer-dist \
    --no-interaction \
    --ignore-platform-req=php+
EOF

COPY . .
COPY --from=assets /build/public/build ./public/build
# Published in public/ by filament:upgrade, run by composer dump-autoload
COPY --from=assets /build/resources/js/dist ./resources/js/dist

RUN <<EOF
set -e
composer dump-autoload --optimize --no-dev --no-interaction
# public/storage link (the entrypoint runs as www-data and cannot write public/)
ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage
# mount point of the public volume shared with nginx: Docker initializes a new
# named volume with the owner of this directory, so www-data can sync into it
mkdir -p /var/www/html/public-vol
chown -R www-data:www-data \
    /var/www/html/storage \
    /var/www/html/bootstrap/cache \
    /var/www/html/public-vol
chmod -R 775 \
    /var/www/html/storage \
    /var/www/html/bootstrap/cache
EOF

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zephyr.ini
COPY docker/php/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

USER www-data
EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
CMD ["php-fpm"]
