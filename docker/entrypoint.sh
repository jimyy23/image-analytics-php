#!/bin/sh
set -e

if [ "$1" = apache2-foreground ]; then
    # Refresh optional GeoLite databases outside visitor requests, as the PHP user.
    (
        sleep 20
        while true; do
            if setpriv --reuid=www-data --regid=www-data --clear-groups \
                php /var/www/image-analytics-private/app/maxmind-cron.php; then
                sleep 21600
            else
                sleep 900
            fi
        done
    ) &
fi
exec docker-php-entrypoint "$@"
