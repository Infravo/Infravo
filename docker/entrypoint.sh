#!/bin/sh
# Starts PHP-FPM, the queue worker or the scheduler depending on the role; anything else is run unchanged.
set -eu

cd /var/www/html

prepare() {
    mkdir -p storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
    [ -L public/storage ] || php artisan storage:link --no-interaction >/dev/null 2>&1 || true
    php artisan config:cache --no-interaction >/dev/null
    # Livewire derives its routes from APP_KEY, so cache them at runtime, not while building.
    php artisan route:cache --no-interaction >/dev/null
}

case "${1:-fpm}" in
    fpm)
        prepare
        exec php-fpm -F
        ;;
    queue)
        prepare
        exec php artisan queue:work redis --sleep=3 --tries=3 --timeout=300 --max-time=3600
        ;;
    scheduler)
        prepare
        exec php artisan schedule:work
        ;;
    artisan)
        shift
        prepare
        exec php artisan "$@"
        ;;
    *)
        exec "$@"
        ;;
esac
