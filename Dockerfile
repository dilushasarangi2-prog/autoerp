# Stage 1: Build React + Vite production assets
FROM node:22-alpine AS frontend
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
COPY public ./public

# Optional build-time variables for Vite (defaults match .env.example)
ARG VITE_API_BASE_URL=/
ARG VITE_APP_NAME=AutoERP
ARG VITE_PLATFORM_PUBLIC_URL=
ARG VITE_TENANT_LOCAL_FALLBACK_ENABLED=false

ENV VITE_API_BASE_URL=${VITE_API_BASE_URL} \
    VITE_APP_NAME=${VITE_APP_NAME} \
    VITE_PLATFORM_PUBLIC_URL=${VITE_PLATFORM_PUBLIC_URL} \
    VITE_TENANT_LOCAL_FALLBACK_ENABLED=${VITE_TENANT_LOCAL_FALLBACK_ENABLED}

RUN npm run build

# Stage 2: PHP 8.2-FPM + Nginx production container for Cloud Run
FROM php:8.2-fpm-bookworm

WORKDIR /var/www/html

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        nginx \
        gettext-base \
        git \
        unzip \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        libxml2-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        sockets \
        xml \
        zip \
    && php -r "exit(extension_loaded('pdo_pgsql') && extension_loaded('pdo_mysql') ? 0 : 1);" \
    && rm -rf /var/lib/apt/lists/*

# Map X-Forwarded-Proto: https to FastCGI HTTPS=on behind Cloud Run / Firebase Hosting
RUN printf 'map $http_x_forwarded_proto $fastcgi_https {\n    default $https;\n    https on;\n}\n' \
    > /etc/nginx/conf.d/00-proxy-https.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --prefer-dist \
        --no-interaction \
        --optimize-autoloader \
        --no-scripts

COPY . .
COPY --from=frontend /app/public/build ./public/build

RUN TENANT_CENTRAL_HOSTS=build.invalid composer dump-autoload --optimize --no-dev --no-interaction \
    && TENANT_CENTRAL_HOSTS=build.invalid php artisan package:discover --ansi \
    && rm -f /etc/nginx/sites-enabled/default /etc/nginx/conf.d/default.conf

COPY docker/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

# Production PHP/OPcache defaults (tuned for 512MB containers like Render Free / Cloud Run)
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.validate_timestamps=0"; \
        echo "opcache.memory_consumption=64"; \
        echo "opcache.max_accelerated_files=10000"; \
        echo "upload_max_filesize=20M"; \
        echo "post_max_size=24M"; \
        echo "memory_limit=256M"; \
    } > /usr/local/etc/php/conf.d/autoerp.ini \
    && { \
        echo "[www]"; \
        echo "pm = dynamic"; \
        echo "pm.max_children = 5"; \
        echo "pm.start_servers = 2"; \
        echo "pm.min_spare_servers = 1"; \
        echo "pm.max_spare_servers = 3"; \
    } > /usr/local/etc/php-fpm.d/zz-autoerp.conf

ENV PORT=8080
EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
