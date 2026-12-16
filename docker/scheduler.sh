#!/usr/bin/env bash
# Pixilink backend — scheduler container. Replaces websitemanager's crontab on the
# old box: `schedule:run` every minute (all jobs are in routes/console.php).
# Off unless SCHEDULER_ENABLED=true: billing, price alerts and articles must run on
# one server only, so turn it on at cutover, after the old crontab is disabled.
cd /var/www/html
if [ "${SCHEDULER_ENABLED:-false}" != "true" ]; then
  echo "scheduler disabled (SCHEDULER_ENABLED != true); idling"
  exec sleep infinity
fi
while true; do
  su -s /bin/sh www-data -c 'php artisan schedule:run' >> storage/logs/scheduler.log 2>&1 &
  sleep $((60 - $(date +%s) % 60))
done
