<?php

declare(strict_types=1);

return [
    // Max seconds any single HTTP probe may take.
    'http_timeout' => (int) env('SCANNER_HTTP_TIMEOUT', 10),

    // User-Agent presented to targets (identifies your own scanner).
    'user_agent' => env('SCANNER_USER_AGENT', 'StoreScanner/1.0 (+security)'),

    // Days-before-expiry threshold that triggers a TLS finding.
    'tls_expiry_warning_days' => (int) env('SCANNER_TLS_EXPIRY_DAYS', 14),
];
