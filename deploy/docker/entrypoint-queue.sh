#!/bin/sh
# Queue worker: processes scan jobs (scans queue first, then default).
set -e
exec php artisan queue:work --queue=scans,default --sleep=1 --tries=1 --max-time=3600
