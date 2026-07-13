<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

class Remediation
{
    /** @var array<string,string> */
    private const MAP = [
        'security_headers' => 'Add the missing security response headers (e.g. Content-Security-Policy, X-Content-Type-Options, X-Frame-Options).',
        'cookie_flags' => 'Set the Secure, HttpOnly, and SameSite attributes on session cookies.',
        'exposed_paths' => 'Block public access to the exposed path and remove sensitive files from the web root.',
        'tls_config' => 'Renew or repair the TLS certificate and disable weak protocols and ciphers.',
        'composer_audit' => 'Upgrade the affected PHP (Composer) package to a fixed version.',
        'npm_audit' => 'Upgrade the affected JavaScript (npm) package to a fixed version.',
        'scan' => 'The scan could not complete; verify the store is reachable and re-run it.',
    ];

    public static function for(string $checkKey): string
    {
        return self::MAP[$checkKey] ?? "Review this finding's evidence and apply the recommended fix.";
    }
}
