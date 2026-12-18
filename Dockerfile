# syntax=docker/dockerfile:1
# Pin ke rilis PHP 8.4.27 untuk menutup CVE-2026-109618 & CVE-2026-109619 (PHP2Shell RCE).
# Jangan turunkan di bawah 8.4.27 selama branch 8.4 (fixed: 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12).
# Base image diambil dari Docker Hub official: pull image publik tidak dihitung rate-limit
# pada GitHub-hosted runner, berbeda dengan public.ecr.aws yang sering balas 429 (Data limit exceeded).
FROM php:8.4.27-fpm-alpine

# Set working directory
WORKDIR /var/www/html

# 1. Install runtime dependencies (nginx, supervisor, mysql-client)
RUN apk add --no-cache \
    nginx \
    supervisor \
    curl \
    mysql-client

# 2. Install PHP extensions cepat (tanpa intl yang memakan waktu compile C++ 8-10 menit)
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions \
    pdo_mysql \
    bcmath \
    zip \
    exif \
    gd \
    opcache \
    pcntl

# 3. Salin binary Composer dari image official Docker Hub (pull publik bebas rate-limit di GitHub-hosted runner)
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1

# 4. Copy file composer terlebih dahulu agar layer cache terjaga saat kode berubah
COPY composer.json composer.lock ./

# 5. Install dependensi dengan BuildKit cache agar tidak unduh ulang dari internet tiap deploy
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs

# 6. Copy source code aplikasi
COPY . .

# 7. Generate autoloader teroptimasi
RUN composer dump-autoload --optimize --no-dev --no-interaction --no-scripts --ignore-platform-reqs

# 8. Buat direktori storage & atur hak akses (hanya pada folder yang butuh tulis)
RUN mkdir -p storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# 9. Copy file konfigurasi server & crontab ringan untuk schedule:run
COPY docker/nginx.conf /etc/nginx/http.d/default.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-custom.ini
COPY docker/www.conf /usr/local/etc/php-fpm.d/zz-custom-pool.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN echo "*/5 * * * * su -s /bin/sh www-data -c 'php -d memory_limit=64M /var/www/html/artisan schedule:run >> /dev/null 2>&1'" > /etc/crontabs/root \
    && chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=5 \
    CMD curl -f http://127.0.0.1/up || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf"]
