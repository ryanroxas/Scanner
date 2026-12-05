<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Finding;
use App\Scanner\Severity;

class Remediation
{
    /**
     * An Error finding means the check could not run, so the check's own fix-it advice
     * is actively misleading -- "set the Secure flag on session cookies" reads as a real
     * result when nothing was ever inspected.
     */
    private const COULD_NOT_RUN = 'This check could not complete; verify the store is reachable and re-run the scan.';

    /** @var array<string,string> */
    private const MAP = [
        'security_headers' => 'Add the missing security response headers (e.g. Content-Security-Policy, X-Content-Type-Options, X-Frame-Options).',
        'cookie_flags' => 'Set the Secure, HttpOnly, and SameSite attributes on session cookies.',
        'exposed_paths' => 'Block public access to the exposed path and remove sensitive files from the web root.',
        'tls_config' => 'Renew or repair the TLS certificate and disable weak protocols and ciphers.',
        'composer_audit' => 'Upgrade the affected PHP (Composer) package to a fixed version.',
        'npm_audit' => 'Upgrade the affected JavaScript (npm) package to a fixed version.',
        'scan' => 'The scan could not complete; verify the store is reachable and re-run it.',
        'payment_script_inventory' => 'Review each third-party script loaded on the payment page and confirm it is authorized and necessary (PCI DSS 6.4.3).',
        'payment_script_sri' => 'Add a Subresource Integrity (integrity=) attribute to the payment-page script, or self-host it.',
        'payment_page_csp' => 'Set a strict Content-Security-Policy on the checkout page: an explicit script-src allowlist with no unsafe-inline or wildcard.',
        'external_script_drift' => 'Investigate the new or changed third-party script on the checkout page and confirm the change was authorized (PCI DSS 11.6.1).',
        'seo_title' => 'Give the page a unique, descriptive <title> of roughly 10–60 characters.',
        'seo_meta_description' => 'Add a <meta name="description"> of roughly 50–160 characters summarising the page.',
        'seo_canonical' => 'Declare an absolute canonical URL with <link rel="canonical" href="https://…"> to avoid duplicate-content dilution.',
        'seo_social' => 'Add Open Graph (og:title, og:image) and Twitter card tags so shared links render a rich preview.',
        'seo_indexability' => 'Remove the noindex directive (meta robots / X-Robots-Tag) if this page should appear in search results.',
        'seo_sitemap' => 'Publish an XML sitemap at /sitemap.xml and reference it from robots.txt.',
    ];

    public static function for(string $checkKey): string
    {
        return self::MAP[$checkKey] ?? "Review this finding's evidence and apply the recommended fix.";
    }

    /** Remediation for a persisted finding, accounting for checks that never ran. */
    public static function forFinding(Finding $finding): string
    {
        if ($finding->severity === Severity::Error) {
            return self::COULD_NOT_RUN;
        }

        return self::for($finding->check_key);
    }
}
