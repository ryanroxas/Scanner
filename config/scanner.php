<?php

declare(strict_types=1);

return [
    // Admin login seeded by the `scanner:operator` command (run on deploy).
    // Leave either blank to skip seeding.
    'admin_email' => env('SCANNER_ADMIN_EMAIL'),
    'admin_password' => env('SCANNER_ADMIN_PASSWORD'),

    // Max seconds any single HTTP probe may take.
    'http_timeout' => (int) env('SCANNER_HTTP_TIMEOUT', 10),

    // User-Agent presented to targets (identifies your own scanner).
    'user_agent' => env('SCANNER_USER_AGENT', 'RxScanner/1.0 (+security)'),

    // Days-before-expiry threshold that triggers a TLS finding.
    'tls_expiry_warning_days' => (int) env('SCANNER_TLS_EXPIRY_DAYS', 14),

    // Base directory where the control-plane stages each site's lockfiles,
    // as {manifest_path}/{site_id}/composer.lock and .../package-lock.json.
    'manifest_path' => env('SCANNER_MANIFEST_PATH', storage_path('app/manifests')),

    // Seconds over which scheduled scans are randomly spread to avoid a thundering herd.
    'jitter_window_seconds' => (int) env('SCANNER_JITTER_WINDOW', 600),

    // Upper bound (seconds) on a single scan's wall-clock; bounds the per-site
    // overlap lock so a hard worker death can never wedge a site permanently.
    'scan_lock_seconds' => (int) env('SCANNER_SCAN_LOCK_SECONDS', 600),

    // Source-repository code scanning: shallow clones live in one directory per
    // scan id under workspace_path and are swept once older than scan_lock_seconds.
    'repo' => [
        'workspace_path' => env('SCANNER_REPO_WORKSPACE_PATH', storage_path('app/repo-workspaces')),
        'clone_timeout' => (int) env('SCANNER_REPO_CLONE_TIMEOUT', 120),
        'max_mb' => (int) env('SCANNER_REPO_MAX_MB', 500),
        'git_binary' => env('SCANNER_REPO_GIT_BINARY', 'git'),
    ],

    // Trivy runs offline (--skip-db-update); the vulnerability DB must be pre-seeded in cache_dir.
    'trivy' => [
        'binary' => env('SCANNER_TRIVY_BINARY', 'trivy'),
        'timeout' => (int) env('SCANNER_TRIVY_TIMEOUT', 300),
        'cache_dir' => env('SCANNER_TRIVY_CACHE_DIR', storage_path('app/trivy-cache')),
    ],

    // Outbound request throttle (per target host).
    'rate_limit' => [
        'per_host_per_minute' => (int) env('SCANNER_RATE_LIMIT_PER_HOST', 120),
        'max_wait_ms' => (int) env('SCANNER_RATE_LIMIT_MAX_WAIT_MS', 1000),
    ],

    // Advisory cache is flagged "stale" in reports if the newest synced_at is older than this.
    'advisory_staleness_days' => (int) env('SCANNER_ADVISORY_STALENESS_DAYS', 3),

    // Path of the checkout/payment page to inspect for PCI payment-page checks.
    // A per-site override lives in site_scan_settings.checkout_path; '' disables the checks.
    'checkout_path' => env('SCANNER_CHECKOUT_PATH', '/checkout'),

    // Hosts to treat as first-party (e.g. your own CDN) so their scripts aren't flagged third-party.
    'first_party_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SCANNER_FIRST_PARTY_HOSTS', '')),
    ))),
];
