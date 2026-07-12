# Scanner Scheduling & Dispatch (Phase 6) — Design

**Date:** 2026-07-12
**Status:** Approved (design phase complete)
**Owner:** Ryan
**Parent design:** `2026-07-11-ecommerce-security-scanner-design.md` §9 (this refines that phase)

## 1. Purpose & Scope

Turn the scanner from "invoke a check suite against one store" into "scans run
automatically on each store's schedule and on-demand, through one identical code
path, without self-DDoSing infrastructure at ≥10,000 stores."

Phase 5 (eCommerce/PCI checks) is intentionally deferred to the end of the build;
this phase (originally Phase 6) is being built next so scans run end-to-end.

**In scope**
- A queued per-store scan job (isolation + retry) wrapping the existing `ScanStore`.
- A per-minute `DispatchDueScansJob`: select due stores, bump `next_due_at`,
  dispatch jittered per-store jobs as a batch.
- Scheduler registration for `DispatchDueScansJob` and the existing `AdvisorySyncJob`.
- A tested outbound rate-limiter seam consulted by the `Prober`, keyed by host.
- On-demand dispatch through the same queued job (command flag / dispatch method).
- The `store_scan_settings (enabled, next_due_at)` index the dispatch query needs.

**Out of scope (deferred, documented in §7)**
- Horizon supervisors + Redis connection (ops/deploy config).
- Global cross-host outbound budget + aggressive per-host tuning.
- HTTP on-demand endpoint (arrives with the control-plane UI).
- Report emails (Phase 7).

## 2. Key Decisions (from brainstorming)

| Question | Decision |
|---|---|
| Redis + Horizon | **Driver-agnostic now, defer Horizon runtime.** Build all dispatch/scheduling logic against Laravel's queue/scheduler abstractions; works on the `database` driver for dev/test (`Bus::fake` in tests). Horizon + Redis are a documented ops step, treated like the network-glue classes (`SocketCertificateFetcher`, `HttpOsvRecordSource`). |
| Outbound rate limiting | **Jitter + concurrency now; per-host limiter as a tested seam.** Jittered batched dispatch is the real thundering-herd prevention; a small `OutboundRateLimiter` seam is wired into the `Prober` with a generous default and unit-tested at the permit/deny boundary. Global budget + aggressive tuning deferred to ops. |
| On-demand surface | **Queued job via command/method, no HTTP yet.** On-demand = dispatch the same `ScanStoreJob` with `trigger=on_demand`; the existing synchronous `scanner:scan` stays for local runs. An HTTP endpoint lands with the control-plane UI — the job is the seam it will call. |

## 3. Architecture

Reuses the existing seams unchanged: `ScanStore::execute(Store, trigger): Scan`,
`ScanRunner`, `StoreScanSetting` (`enabled`, `frequency`, `next_due_at`), `Prober`.

New components:

1. **`App\Scanner\Scheduling\ScanStoreJob` (implements `ShouldQueue`)** — wraps
   `ScanStore::execute(Store, trigger)`. One store per job = isolation + retry.
   - `WithoutOverlapping($store->id)` middleware → a store is never scanned twice
     concurrently.
   - Bounded `$tries` and `$backoff`.
   - `failed(Throwable)` marks the scan `failed` and persists a
     "scan failed — <reason>" **error finding** (fail-loud; wires the parent
     design's deferred `scans.status='failed'` fatal path). Never a silent gap.
   - Runs on a dedicated `scans` queue connection/name.

2. **`App\Scanner\Scheduling\DispatchDueScansJob` (implements `ShouldQueue`)** —
   the scheduler's per-minute worker.
   - Selects `store_scan_settings WHERE enabled = true AND next_due_at <= now()`,
     **chunked** (e.g. `chunkById(500)`) so 10k rows never load at once.
   - Per due store, in this order: (a) bump `next_due_at = now() + frequencyInterval`
     **at dispatch time** so the store is never re-selected within the same window
     even if its scan runs late; (b) dispatch a `ScanStoreJob(store, 'scheduled')`
     with a random **delay (jitter)** uniformly across a configurable window
     (default 0–600s) to spread outbound load.
   - Dispatched jobs are collected into a Laravel Bus batch for observability.

3. **`App\Scanner\Scheduling\OutboundRateLimiter`** — consulted by `Prober` before
   each outbound request, keyed by target host, backed by Laravel's `RateLimiter`
   (cache driver in dev, Redis in prod). Generous default from
   `config('scanner.rate_limit.per_host_per_minute')`. Over-budget behavior:
   the limiter reports "not now" and the Prober applies bounded backpressure
   (short wait, capped) rather than dropping the request. Phase 6 wires it and
   unit-tests the permit/deny boundary; global budget deferred.

4. **Scheduler registration** (`routes/console.php` via the `Schedule` facade):
   - `Schedule::job(new DispatchDueScansJob)->everyMinute()->withoutOverlapping();`
   - `Schedule::job(new AdvisorySyncJob)->daily();`

5. **`App\Scanner\Scheduling\Frequency`** — maps `daily|weekly|monthly` →
   `CarbonInterval` for the `next_due_at` bump. Unknown/malformed frequency
   defaults to weekly (safe, documented) rather than throwing mid-dispatch.

6. **On-demand path** — `scanner:scan --queue` (and a `ScanStoreJob::dispatch`
   convenience) dispatches the identical job with `trigger=on_demand`. Existing
   synchronous `scanner:scan` unchanged.

7. **Migration** — add index `store_scan_settings (enabled, next_due_at)` for the
   dispatch selection query.

## 4. Data Flow

```
Scheduler (1-min cron, single node)
  └── DispatchDueScansJob
        ├── select enabled AND next_due_at <= now()  (chunked)
        └── per store:
              ├── next_due_at = now() + frequencyInterval   (bump BEFORE dispatch)
              └── ScanStoreJob(store, 'scheduled')  → 'scans' queue, jittered delay
                    └── worker: ScanStore::execute(store, 'scheduled')
                          └── ScanRunner.run(target, scan)   (existing)
                                └── Prober (rate-limited outbound) → findings persisted

On-demand:  scanner:scan --queue {id}  → ScanStoreJob(store, 'on_demand')  → same worker path
```

## 5. Error Handling & Isolation

Fail loud, never silently pass:
- **Per-job isolation:** one store's `ScanStoreJob` failure never blocks others.
- **`ScanStoreJob::failed()`** → scan marked `failed` + a persisted error finding
  ("scan failed — target unreachable / <reason>"), not a silent gap. Bounded
  `$tries`/`$backoff`.
- **`WithoutOverlapping($store->id)`** → no concurrent duplicate scan of one store.
- **`next_due_at` bumped at dispatch time** → a slow or failed run cannot cause
  re-dispatch within the same window.
- **Mid-chunk crash of `DispatchDueScansJob`** → already-bumped stores won't
  re-dispatch; not-yet-bumped stores are picked up on the next minute.
  `DispatchDueScansJob` implements `ShouldBeUnique` (with a self-expiring
  `uniqueFor` TTL) so only one dispatcher executes at a time even across
  multiple workers — the scheduler-level `withoutOverlapping()` only guards
  the enqueue, not the queued job's execution.
- **Rate limiter** degrades to bounded backpressure, never an unbounded stall.

## 6. Testing Strategy

No Redis in the test environment — everything runs on the `database`/`sync`
drivers with `Bus::fake()` / `Queue::fake()`:
- **`DispatchDueScansJob`:** seed due, not-yet-due, and disabled stores → assert
  only due stores dispatch a `ScanStoreJob` (count + trigger via `Bus::fake`),
  `next_due_at` bumped correctly per frequency, and a jitter delay is applied.
- **`ScanStoreJob`:** happy path runs `ScanStore` and persists findings; the
  `failed()` path marks the scan `failed` and writes an error finding.
- **`OutboundRateLimiter`:** permits up to the budget then denies within the
  window; resets after it (array cache, injected key/limit — no real sleeping).
- **`Frequency`:** daily/weekly/monthly → correct interval; unknown → weekly.
- **On-demand:** `scanner:scan --queue {id}` dispatches a `ScanStoreJob` with
  `trigger=on_demand`; the plain `scanner:scan {id}` still runs synchronously.
- **Scheduler registration:** the schedule contains a per-minute
  `DispatchDueScansJob` entry and a daily `AdvisorySyncJob` entry.

## 7. Deferred (documented, not built this phase)

- **Horizon supervisors + Redis connection** — an ops/deploy config concern; the
  dispatch logic that carries the correctness risk is driver-agnostic and lands here.
- **Global (cross-host) outbound budget** and aggressive per-host tuning — the
  seam and a per-host default ship now; the numbers are an ops knob.
- **HTTP on-demand endpoint** (`POST /stores/{id}/scan`) — arrives with the
  control-plane UI; `ScanStoreJob` is the seam it will dispatch.
- **Report emails** — Phase 7 (`ScanCompleted` event → Mailable).

## 8. References

- Parent design §9 (Scheduling, Dispatch & Reporting), §4 (Scalability), §10 (Error Handling).
- Laravel Scheduling, Queues, Bus Batching, Job Middleware (`WithoutOverlapping`, `RateLimited`), `RateLimiter` facade.
