#!/usr/bin/env sh
set -eu

export PORT="${PORT:-8080}"

# Staging must never fall through to the public application configuration.
if [ -n "${AUTOERP_RENDER_STAGE:-}" ] || [ "${RENDER_SERVICE_NAME:-}" = autoerp-gateb-stage ] || [ "${DB_USERNAME:-}" = autoerp_stage_probe.dlcqhnvytgtyqkxlpvwj ]; then
    php docker/staging/check.php --startup
    install -o root -g www-data -m 0640 /etc/secrets/staging.htpasswd /run/staging.htpasswd
    envsubst '${PORT}' < docker/staging/nginx.conf.template > /etc/nginx/conf.d/default.conf
    nginx -t
    php-fpm -D
    exec nginx -g 'daemon off;'
fi

mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    storage/app/private \
    storage/app/tenant-private \
    storage/app/public \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

if [ -n "${APP_KEY:-}" ]; then
    php artisan config:clear --no-interaction >/dev/null 2>&1 || true
    php artisan config:cache --no-interaction
    php artisan view:cache --no-interaction
fi

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf
echo "AutoERP starting php-fpm and nginx on port ${PORT}..."

php-fpm -D
exec nginx -g 'daemon off;'
