FROM php:8.3-cli

# GD serve alle miniature dei prodotti nel PDF del preventivo (anche .webp).
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_pgsql gd \
    && php -r 'exit(extension_loaded("curl") && extension_loaded("mbstring") ? 0 : 1);' \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY . /app

RUN mkdir -p /app/assets/images/products /app/assets/orders \
    && chown -R www-data:www-data \
        /app/assets/images/products \
        /app/assets/orders \
    && chmod -R 775 \
        /app/assets/images/products \
        /app/assets/orders

ENV PORT=8080

# Più processi PHP in parallelo: con un solo processo una richiesta lenta
# (un PDF del preventivo, un upload di foto) bloccherebbe tutte le altre.
ENV PHP_CLI_SERVER_WORKERS=4

EXPOSE 8080

USER www-data

CMD ["sh", "-c", "php scripts/restore-uploads.php && php scripts/init-db.php &&php scripts/seed-catalog.php && php scripts/seed-galleries.php && (php scripts/seed-product-additions.php || echo 'Nuovi prodotti non importati: avvio comunque il sito') && (php scripts/seed-photo-updates.php || echo 'Foto non aggiornate: avvio comunque il sito') && (php scripts/seed-price-changes.php || echo 'Prezzi non cambiati: avvio comunque il sito') && php scripts/classify-product-types.php && if [ -n \"$ADMIN_EMAIL\" ] && [ -n \"$ADMIN_PASSWORD\" ]; then php scripts/create-admin.php; fi && exec php -d display_errors=0 -d log_errors=1 -d expose_php=0 -d upload_max_filesize=10M -d post_max_size=60M -d max_file_uploads=30 -S 0.0.0.0:${PORT:-8080} -t /app /app/router.php"]
