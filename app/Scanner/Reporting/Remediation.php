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

    /** Title prefix ScanRunner gives the Error finding for a failed repository clone. */
    private const REPO_UNREACHABLE_TITLE = 'Repository could not be cloned';

    private const REPO_UNREACHABLE = 'The repository could not be cloned. Check the repository URL, branch and access token; the token may have expired or lack read access.';

    /** @var array<string,string> */
    private const MAP = [
        'security_headers' => 'Add the missing security response headers (e.g. Content-Security-Policy, X-Content-Type-Options, X-Frame-Options).',
        'cookie_flags' => 'Set the Secure, HttpOnly, and SameSite attributes on session cookies.',
        'exposed_paths' => 'Block public access to the exposed path and remove sensitive files from the web root.',
        'tls_config' => 'Renew or repair the TLS certificate and disable weak protocols and ciphers.',
        'composer_audit' => 'Upgrade the affected PHP (Composer) package to a fixed version.',
        'npm_audit' => 'Upgrade the affected JavaScript (npm) package to a fixed version.',
        'code_dependencies' => 'Upgrade the affected package to the fixed version shown (or later) in the repository\'s lockfile and redeploy; if there is no fix yet, replace or remove the dependency.',
        'code_secrets' => 'Rotate or revoke the exposed secret first, then remove it from the repository and its history (e.g. git filter-repo); deleting the file alone leaves it in earlier commits.',
        'code_misconfig' => 'Apply the resolution shown for this rule to the flagged file and commit the change.',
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
        'a11y_img_alt' => 'Add descriptive alt text to meaningful images; use alt="" for purely decorative ones.',
        'a11y_html_lang' => 'Set the page language with <html lang="en"> (or the right code) so assistive tech reads it correctly.',
        'a11y_link_text' => 'Give every link discernible text, or an aria-label / alt text when it is icon-only.',
        'a11y_form_labels' => 'Associate each form control with a <label for> or an aria-label.',
        'a11y_headings' => 'Use exactly one <h1> and a logical heading order to structure the page.',
        'perf_page_weight' => 'Trim and compress the HTML, and defer non-critical content, to reduce document size.',
        'perf_dom_size' => 'Simplify the markup and avoid deeply nested wrappers to shrink the DOM.',
        'perf_render_blocking' => 'Defer or async non-critical scripts and inline critical CSS to unblock first paint.',
        'perf_caching' => 'Send Cache-Control (and an ETag/Last-Modified) so browsers and CDNs can cache responses.',
        'bp_https_redirect' => 'Redirect all plain-HTTP requests to HTTPS with a 301, and add HSTS.',
        'bp_viewport' => 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> for mobile rendering.',
        'bp_charset' => 'Declare <meta charset="utf-8"> as the first element in <head>.',
        'bp_doctype' => 'Start the document with <!DOCTYPE html> to render in standards mode.',
        'bp_favicon' => 'Add a <link rel="icon"> or serve /favicon.ico.',
    ];

    public static function for(string $checkKey): string
    {
        return self::MAP[$checkKey] ?? "Review this finding's evidence and apply the recommended fix.";
    }

    /** Remediation for a persisted finding, accounting for checks that never ran. */
    public static function forFinding(Finding $finding): string
    {
        if ($finding->severity === Severity::Error) {
            // The title is the only persisted trace of the failure kind (the
            // identity is hashed into the fingerprint).
            return str_starts_with((string) $finding->title, self::REPO_UNREACHABLE_TITLE)
                ? self::REPO_UNREACHABLE
                : self::COULD_NOT_RUN;
        }

        return self::for($finding->check_key);
    }
}
