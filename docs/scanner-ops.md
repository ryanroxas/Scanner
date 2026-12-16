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

## Repository scanning (git + Trivy)

A site with a **Source repository** (site edit form) gets the Code checks —
`code_dependencies`, `code_secrets`, `code_misconfig` — whenever its template
includes them: **Code** (Code checks + Composer/npm advisories), **Full
security** and **Everything**, or a Custom pick. A scan that runs a Code check
shallow-clones the repository into `storage/app/repo-workspaces/<scan id>`
(deleted when the scan ends) and runs `trivy fs` on it **offline**.

### Access token

- Public repositories need no token. For private ones, create a token with
  **read-only `contents`** access to that one repository and nothing else
  (GitHub fine-grained PAT: *Repository access → only this repo*, *Contents:
  Read-only*; GitLab: `read_repository`; Bitbucket: repository read).
- Username is optional and defaults to `x-access-token` (what GitHub expects).
- The token is stored encrypted, sent only to the repository's own host as an
  HTTP auth header (never in argv, the clone URL or `.git/config`) and scrubbed
  from any git error. Changing the repository host without entering a new token
  clears the saved one.

### Composer / npm advisories and the clone

`composer_audit` / `npm_audit` read `composer.lock` / `package-lock.json` from
the root of the clone **only when a Code check triggered the clone in that same
scan** (e.g. the Code template). Otherwise — no repository, a template without
Code checks, or a clone with no lockfile — they fall back to the staged
manifests in `storage/app/manifests/<site id>/`, exactly as before. A failed
clone marks those audits errored rather than resolving their findings.

### Trivy DB cadence

- The image ships a pinned, sha256-verified Trivy (`TRIVY_VERSION` in
  `deploy/docker/app.Dockerfile`) and `git` from Debian apt.
- Scans never download anything (`--skip-db-update --skip-java-db-update
  --skip-check-update --offline-scan`). The vulnerability DB lives in
  `storage/app/trivy-cache` (`SCANNER_TRIVY_CACHE_DIR`) on the `scanner-storage`
  volume, shared by every container. The unpacked DB is ~2 GB — size the
  volume's disk accordingly.
- `php artisan scanner:trivy-db-update` downloads the vulnerability DB only
  (`trivy image --download-db-only`, 600 s timeout). Misconfiguration checks use
  the bundle embedded in the binary and the Java DB is never downloaded. That is
  safe because `trivy fs` does not analyse Java archives at all: `.jar`, `.war`
  and `.ear` files in a repository are skipped (Trivy reads them only in image /
  rootfs mode), so they neither break a scan nor produce findings. Maven
  `pom.xml` and Gradle lockfiles are still scanned against the vulnerability DB
  (verified with Trivy 0.77.0 against a fixture holding a composer.lock, a
  pom.xml, a Dockerfile and three jars, run offline with the scan's exact argv).
- The scheduler runs it **daily**. On first start the `app` container runs it in
  the background if `trivy-cache/db/trivy.db` is missing; a failed download only
  logs a warning. Until a DB exists, Code checks report an error — run the
  command by hand: `docker compose exec app php artisan scanner:trivy-db-update`.
- Bumping Trivy: check the project's security advisories first (v0.69.4 was a
  compromised release), then update `TRIVY_VERSION` and both
  `TRIVY_SHA256_*` ARGs from that release's `trivy_<ver>_checksums.txt`.

### Job timing

| Setting | Default | Why |
|---|---|---|
| `SCANNER_SCAN_LOCK_SECONDS` (`scanner.scan_lock_seconds`) | 900 | Per-site overlap lock, `ScanSiteJob::$timeout` and the worker's `--timeout`; also the age after which stale clone workspaces are swept. |
| `DB_QUEUE_RETRY_AFTER` (`config/queue.php` default; override in the stack env file) | 960 | Must stay above the timeout, or a long scan is handed to a second worker while still running. |
| `SCANNER_REPO_CLONE_TIMEOUT` / `SCANNER_REPO_MAX_MB` | 120 s / 500 MB | Clone bounds. |
| `SCANNER_TRIVY_TIMEOUT` | 300 s | One `trivy fs` run; also passed to Trivy as `--timeout` so its internal 5 min default never cuts a longer setting short. |

Raise `SCANNER_SCAN_LOCK_SECONDS` and `DB_QUEUE_RETRY_AFTER` together in the stack env file (keep
retry_after larger). The worker timeout is enforced with SIGALRM, so it
**requires the `pcntl` PHP extension** (installed in the image); without it
Laravel silently ignores `--timeout` / `ScanSiteJob::$timeout`.

### One worker, and adding a second

The stack runs a single `queue-worker`, so scans run one at a time: a large
repository scan (clone + Trivy, up to ~15 min) delays every scan queued behind
it. That keeps CPU/memory and outbound load predictable on a small box. If the
queue backs up, add a second worker — the per-site overlap lock already
prevents two workers scanning the same site:

```sh
docker compose -f deploy/docker-compose.yml up -d --scale queue-worker=2
```

or make it permanent with `deploy: { replicas: 2 }` under the `queue-worker`
service. Both replicas share the `scanner-storage` volume (workspaces are
per-scan; scans only read the Trivy DB and keep their own cache in memory
via `--cache-backend memory`). The daily `scanner:trivy-db-update` (scheduled
`withoutOverlapping`) does rewrite the DB, so a scan that coincides with it can
fail its Code checks with an error; those findings are treated as unknown, not
resolved, and the next scan recovers. Budget roughly 1 CPU and
1 GB RAM extra per concurrent Trivy run; SQLite serializes the queue's writes,
which is fine at a handful of workers.
