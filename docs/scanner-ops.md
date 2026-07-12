# Scanner — Operations Notes

## Queue & scheduler runtime (Phase 6 deferred items)

The dispatch/scheduling logic is driver-agnostic and runs on any Laravel queue
driver. For production at scale:

- Set `QUEUE_CONNECTION=redis` and run **Laravel Horizon** (`composer require laravel/horizon`,
  `php artisan horizon`) to get worker concurrency, autoscaling by queue depth, and a dashboard.
- Run the scheduler on a single node: `* * * * * php artisan schedule:run`.
- Dedicated queues: per-store scans dispatch to the `scans` queue; give it its own
  Horizon supervisor so advisory sync / mail never starve scans.
- Tune outbound throttle via `SCANNER_RATE_LIMIT_PER_HOST`, `SCANNER_RATE_LIMIT_MAX_WAIT_MS`,
  and the dispatch spread via `SCANNER_JITTER_WINDOW`.
- A global (cross-host) outbound budget is not yet enforced — add it alongside the
  per-host limiter when needed.
