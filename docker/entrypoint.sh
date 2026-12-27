#!/usr/bin/env sh
set -eu

export PORT="${PORT:-8080}"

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
    php artisan migrate --force --no-interaction
    php artisan view:cache --no-interaction
fi

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf
echo "AutoERP starting php-fpm and nginx on port ${PORT}..."

php-fpm -D
exec nginx -g 'daemon off;'
