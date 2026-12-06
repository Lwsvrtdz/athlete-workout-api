#!/bin/bash
set -euo pipefail

if [ -z "${APP_KEY:-}" ]; then
    echo "ERROR: APP_KEY is not set. Set it in .env.production (php artisan key:generate --show)." >&2
    exit 1
fi

php artisan config:cache --no-interaction
php artisan event:cache --no-interaction
php artisan view:cache --no-interaction

php-fpm -F &
nginx -g 'daemon off;' &

trap 'kill -TERM $(jobs -p) 2>/dev/null || true; wait || true; exit 0' TERM INT

exit_code=0
wait -n || exit_code=$?

echo "nginx or php-fpm exited unexpectedly (code ${exit_code}); stopping container." >&2
kill -TERM $(jobs -p) 2>/dev/null || true
wait || true
exit 1
