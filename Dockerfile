# =====================================================================
# Dockerfile — FUD OIRMF on Render (PHP 8.2 + Apache + PostgreSQL)
# =====================================================================
# Builds a self-contained Apache/PHP image that serves the 5-file SPA
# and connects to Neon (PostgreSQL) via the DATABASE_URL env var.
# Render auto-detects this Dockerfile and builds it on every push.
# =====================================================================

FROM php:8.2-apache

# 1. System dependencies + PHP extensions required by the app
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libzip-dev \
        unzip \
        zip \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        pgsql \
        zip \
        opcache \
    && rm -rf /var/lib/apt/lists/*

# 2. Enable Apache mod_rewrite (used for clean error pages / future routing)
RUN a2enmod rewrite headers

# 3. Ship a permissive Apache vhost so .php files in the document root
#    are served correctly and uploads/ directory is writable.
COPY apache-config.conf /etc/apache2/conf-enabled/fud-oirmf.conf

# 4. PHP production-tuned ini overrides
COPY php-render.ini /usr/local/etc/php/conf.d/zz-render.ini

# 5. Application code
WORKDIR /var/www/html
COPY . /var/www/html/

# 6. Persist uploaded evidence across Render instance restarts via /data
#    (Render free tier has no persistent disk, so this is a best-effort
#     symlink; uploads will live in the container's ephemeral filesystem.)
RUN mkdir -p /var/www/html/uploads \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 0775 /var/www/html/uploads

# 7. Render injects PORT; Apache listens on 80 by default.
#    Use the PORT env var if provided (Render requirement).
ENV PORT=80
EXPOSE 80

# 8. Run Apache in foreground
CMD ["sh", "-c", "apache2-foreground"]
