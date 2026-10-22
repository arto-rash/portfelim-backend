# syntax=docker/dockerfile:1
FROM php:8.3-fpm-bookworm

# PHP2Shell (CVE-2026-109618, CVE-2026-109619; 21 Oct 2026): 8.3.36 is the first safe 8.3. A cached or
# mirrored base image older than that must not build.
RUN php -r 'if (version_compare(PHP_VERSION, "8.3.36", "<")) { fwrite(STDERR, "PHP ".PHP_VERSION." is vulnerable to PHP2Shell: need 8.3.36 or later\n"); exit(1); }'

# PHP extensions (the mlocati helper pulls in all the apt libraries automatically).
# python3 runs the code in "what does this print?" questions to check their key
# (resources/python/run_snippet.py); supervisor needs it too, but it is named here
# so the check does not depend on that. tesseract + poppler read scanned and PDF
# textbooks for curriculum:ingest (free OCR before any AI page).
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/bin/
RUN install-php-extensions pdo_pgsql pgsql mbstring bcmath gd zip intl exif \
    && apt-get update \
    && apt-get install -y --no-install-recommends nginx supervisor gettext-base python3 \
       tesseract-ocr tesseract-ocr-aze tesseract-ocr-rus poppler-utils \
    && rm -rf /var/lib/apt/lists/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies first for better layer caching
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --no-progress

# Application source
COPY . .

# Finalize autoloader + writable dirs
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Runtime config
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/nginx.conf.template /etc/nginx/templates/app.conf.template
COPY docker/supervisord.conf /etc/supervisor/conf.d/app.conf
COPY docker/start.sh /usr/local/bin/start.sh
RUN chmod +x /usr/local/bin/start.sh \
    && rm -f /etc/nginx/sites-enabled/default

EXPOSE 8080
CMD ["/usr/local/bin/start.sh"]
