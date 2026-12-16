#!/bin/sh
# Queue worker: processes scan jobs (scans queue first, then default).
# --timeout matches scanner.scan_lock_seconds (ScanSiteJob::$timeout) so a hung
# scan is killed by the time its overlap lock expires; DB_QUEUE_RETRY_AFTER (default 960)
# stays above it so a running job is never handed to a second worker.
# The timeout needs the pcntl extension (installed in app.Dockerfile).
set -e
exec php artisan queue:work --queue=scans,default --sleep=1 --tries=1 --max-time=3600 \
  --timeout="${SCANNER_SCAN_LOCK_SECONDS:-900}"
