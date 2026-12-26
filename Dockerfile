FROM php:8.3-apache
# Extensions: pdo_pgsql+sodium for the shop, the rest for MadelineProto
# (gift sales-account MTProto login). Secrets are injected at runtime from
# Railway Variables only, never baked into layers.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libsodium-dev libgmp-dev libzip-dev libpng-dev libxml2-dev \
        unzip git \
 && docker-php-ext-install pdo_pgsql sodium gmp bcmath zip gd sockets \
 && a2enmod rewrite headers \
 && sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\n AllowOverride All\n Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
# Install MadelineProto first (layer cache). .dockerignore keeps .env /
# backups / logs / vendor / session files out of the image.
COPY composer.json ./
RUN composer install --no-dev --no-interaction --optimize-autoloader --no-progress
COPY . /var/www/html
# Mobile flat upload: if the repo contains only uniquely-named flat files
# (src-bootstrap.php, bin-migrate.php, ...), rebuild the real folders.
# No-op when the folder structure was uploaded normally. A stray .env must
# never end up in the image; Railway Variables are the only secret source.
RUN php assemble.php \
 && rm -f .env \
 && chown -R www-data:www-data /var/www/html \
 && find /var/www/html -type f -exec chmod 0644 {} + \
 && find /var/www/html -type d -exec chmod 0755 {} +
# Railway injects PORT (Mahan uses 8080); Apache must listen on it.
# Automatic startup, no manual command ever: before Apache, the container
# runs bin/set-webhook.php, which waits for PostgreSQL, migrates, creates
# the initial admin from ADMIN_USERNAME/ADMIN_PASSWORD and sets the
# Telegram webhook — all from Variables. Then the delivery worker loops in
# the background next to Apache (no separate cron/worker service). If a
# variable is missing, startup logs exactly which one and Apache still
# starts so /health can explain it.
CMD ["sh", "-c", "sed -i \"s/^Listen .*/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:.*>/<VirtualHost *:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf; php bin/set-webhook.php || true; php bin/worker.php --loop & exec apache2-foreground"]
