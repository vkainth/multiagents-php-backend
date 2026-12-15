#!/usr/bin/env bash
# Pixilink backend — scheduler container. Replaces websitemanager's crontab on the
# old box: `schedule:run` every minute (all jobs are in routes/console.php).
cd /var/www/html
while true; do
  su -s /bin/sh www-data -c 'php artisan schedule:run' >> storage/logs/scheduler.log 2>&1 &
  sleep $((60 - $(date +%s) % 60))
done
