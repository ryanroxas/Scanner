#!/bin/sh
# Scheduler: runs routes/console.php (due-scan dispatch every minute, advisory sync daily).
set -e
exec php artisan schedule:work
