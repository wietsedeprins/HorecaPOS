# HorecaPOS - container voor de webtoepassing en de cron-taken (zelfde image).
# Bouwen gebeurt op de server: git pull && docker compose up -d --build (zie docs/DOCKER.md).

# --- Stap 1: PHP-afhankelijkheden (zonder ontwikkeltools) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --optimize-autoloader --ignore-platform-reqs

# --- Stap 2: de toepassing ---
FROM php:8.5-apache

# pdo_mysql is de enige extra extensie die HorecaPOS nodig heeft (mbstring, sodium, curl en zlib zitten
# al in het basisimage). Opcache staat in PHP 8.5 standaard ingebouwd.
RUN set -eux; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql; \
    php -m | grep -qi '^Zend OPcache$' || docker-php-ext-enable opcache; \
    a2enmod rewrite headers deflate; \
    rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-horecapos.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

# Apache als gewone gebruiker (www-data) op poort 8080: geen root nodig, geen poort naar buiten.
RUN set -eux; \
    sed -ri 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf; \
    sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf; \
    mkdir -p /var/run/apache2 /var/lock/apache2; \
    chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2

WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY --chown=root:root . .
RUN set -eux; \
    rm -rf .env installatiekit tests/e2e/shots; \
    php scripts/publish-assets.php; \
    mkdir -p storage/logs storage/cache storage/sessions storage/backups; \
    chown -R www-data:www-data storage; \
    chmod 0755 docker/*.sh

USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/api/health") === false ? 1 : 0);'
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["apache2-foreground"]
