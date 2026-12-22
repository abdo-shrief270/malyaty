#!/bin/sh
# Production: cache configuration, routes, events and Filament's components from the environment, then run the
# command (the web server, `php artisan horizon` or `php artisan schedule:work`). Migrations run from the deploy
# script, once per release.
set -e
php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan filament:cache-components
exec "$@"
