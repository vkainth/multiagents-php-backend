#!/usr/bin/env bash
# Pixilink backend — container entrypoint (web and scheduler).
# Runs at every start, after Coolify has injected the environment variables.
set -e
cd /var/www/html

mkdir -p /run/php storage/app/public storage/framework/cache storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# Coolify passes every key named in docker-compose.yml, empty or not. Drop the empty
# ones so Laravel uses its defaults, as when a key is absent from .env.
for v in $(env | awk -F= '$2 == "" {print $1}'); do unset "$v"; done

# Cache config/views against the injected env. Non-fatal, so a bad cache never
# stops the container from booting.
php artisan config:clear >/dev/null 2>&1 || true
if [ -n "${APP_KEY:-}" ]; then
  su -s /bin/sh www-data -c 'php artisan config:cache' >/dev/null 2>&1 || echo "config:cache skipped (check env vars)" >&2
  su -s /bin/sh www-data -c 'php artisan view:cache'   >/dev/null 2>&1 || true
else
  echo "WARNING: APP_KEY not set — add the settings in Coolify Environment Variables." >&2
fi

# Migrations are NEVER run here: the database is shared with bccondosandhomes.com
# (its own migrations). Run them by hand, deliberately, one app at a time.

exec "$@"
