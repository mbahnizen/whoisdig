# =============================================================================
# WHOISDIG — Dockerfile
# Runs on any Docker host: a VPS behind nginx/Cloudflare, Render, Cloud Run, etc.
# =============================================================================

FROM php:8.3-apache AS production

# ── System dependencies & PHP extensions ─────────────────────────────────────
RUN apt-get update && apt-get install -y --no-install-recommends \
        libicu-dev \
        libcurl4-openssl-dev \
        libonig-dev \
    && docker-php-ext-install \
        intl \
        curl \
        mbstring \
    && apt-get purge -y --auto-remove libicu-dev libcurl4-openssl-dev libonig-dev \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# ── PHP production settings ──────────────────────────────────────────────────
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php = Off\nmemory_limit = 256M\nmax_execution_time = 300\n' \
        > "$PHP_INI_DIR/conf.d/zz-whoisdig.ini"

# ── Apache configuration ─────────────────────────────────────────────────────
RUN a2enmod rewrite headers \
    && sed -ri -e 's/^ServerTokens .*/ServerTokens Prod/' -e 's/^ServerSignature .*/ServerSignature Off/' \
        /etc/apache2/conf-available/security.conf

# Set document root to public/
ENV APACHE_DOCUMENT_ROOT=/app/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/*.conf \
    /etc/apache2/apache2.conf \
    && sed -ri -e 's!/var/www/!/app/!g' /etc/apache2/apache2.conf

# Allow .htaccess overrides (for storage protection)
RUN sed -ri -e 's/AllowOverride None/AllowOverride All/g' \
    /etc/apache2/apache2.conf

# ── Application code ─────────────────────────────────────────────────────────
COPY . /app
WORKDIR /app

# ── Storage directories & permissions ────────────────────────────────────────
RUN mkdir -p /app/storage/cache /app/storage/logs /app/storage/uploads \
    && chown -R www-data:www-data /app/storage \
    && chmod -R 755 /app/storage

# ── Entrypoint (reads $PORT at runtime) ──────────────────────────────────────
COPY docker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# ── Default port ─────────────────────────────────────────────────────────────
ENV PORT=8080
EXPOSE 8080

ENTRYPOINT ["docker-entrypoint.sh"]
