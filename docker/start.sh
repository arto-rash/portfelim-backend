#!/usr/bin/env bash
set -e

# Render injects $PORT (default 10000). Fall back to 8080 for local docker runs.
export PORT="${PORT:-8080}"

# Render the nginx config with the runtime port (only ${PORT} is substituted).
envsubst '${PORT}' < /etc/nginx/templates/app.conf.template > /etc/nginx/conf.d/app.conf

# Cache config using the live environment variables the platform injects.
php artisan config:clear
php artisan config:cache

# Apply database migrations on every boot (safe & idempotent).
php artisan migrate --force || echo ">> Migration failed — check DB_URL / DB_* env vars."

# storage/ is a volume: anything a root process wrote there (one-off artisan
# commands run via `docker compose exec`) goes back to the web user.
chown -R www-data:www-data storage

exec supervisord -c /etc/supervisor/conf.d/app.conf -n
