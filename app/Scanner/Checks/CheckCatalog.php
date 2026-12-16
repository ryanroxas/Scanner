<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

/**
 * The single source of truth for which checks exist, what to call them in the
 * UI, and whether they are passive (safe, read-only) or active (send crafted
 * requests to the target and therefore need explicit authorisation).
 */
final class CheckCatalog
{
    public const PASSIVE = 'passive';

    public const ACTIVE = 'active';

    /**
     * key => [label, group, type, category]. Order here is the order shown in the UI.
     *
     * @var array<string, array{label: string, group: string, type: string, category: string}>
     */
    private const CHECKS = [
        'tls_config' => ['label' => 'TLS configuration & certificate expiry', 'group' => 'Transport', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'security_headers' => ['label' => 'Security response headers', 'group' => 'Headers', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'cookie_flags' => ['label' => 'Cookie flags', 'group' => 'Headers', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'cors_config' => ['label' => 'CORS misconfiguration', 'group' => 'Headers', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'server_banner' => ['label' => 'Server / version banner disclosure', 'group' => 'Headers', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'mixed_content' => ['label' => 'Mixed content (http on https)', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'subresource_integrity' => ['label' => 'Subresource Integrity (SRI)', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'security_txt' => ['label' => 'security.txt & robots.txt', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'exposed_paths' => ['label' => 'Exposed sensitive paths', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'directory_listing' => ['label' => 'Directory listing enabled', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'dns_email_auth' => ['label' => 'DNS email auth (SPF / DMARC)', 'group' => 'DNS', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'dns_caa' => ['label' => 'DNS CAA record', 'group' => 'DNS', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'composer_audit' => ['label' => 'Composer dependency advisories', 'group' => 'Dependencies', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'npm_audit' => ['label' => 'npm dependency advisories', 'group' => 'Dependencies', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'code_dependencies' => ['label' => 'Vulnerable dependencies (repository)', 'group' => 'Code', 'type' => self::PASSIVE, 'category' => CheckCategory::CODE],
        'code_secrets' => ['label' => 'Committed secrets', 'group' => 'Code', 'type' => self::PASSIVE, 'category' => CheckCategory::CODE],
        'code_misconfig' => ['label' => 'IaC / Dockerfile misconfiguration', 'group' => 'Code', 'type' => self::PASSIVE, 'category' => CheckCategory::CODE],
        'payment_page' => ['label' => 'Payment / checkout page hardening', 'group' => 'Content', 'type' => self::PASSIVE, 'category' => CheckCategory::SECURITY],
        'open_redirect' => ['label' => 'Open redirect probe', 'group' => 'Active probes', 'type' => self::ACTIVE, 'category' => CheckCategory::SECURITY],
        'reflected_xss' => ['label' => 'Reflected-XSS marker probe', 'group' => 'Active probes', 'type' => self::ACTIVE, 'category' => CheckCategory::SECURITY],
        'path_probe' => ['label' => 'Sensitive-path probe', 'group' => 'Active probes', 'type' => self::ACTIVE, 'category' => CheckCategory::SECURITY],

        // --- SEO / discoverability (non-security) ---
        'seo_title' => ['label' => 'Page title', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],
        'seo_meta_description' => ['label' => 'Meta description', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],
        'seo_canonical' => ['label' => 'Canonical URL', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],
        'seo_social' => ['label' => 'Social / Open Graph tags', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],
        'seo_indexability' => ['label' => 'Indexability (noindex guard)', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],
        'seo_sitemap' => ['label' => 'XML sitemap', 'group' => 'SEO', 'type' => self::PASSIVE, 'category' => CheckCategory::SEO],

        // --- Accessibility (non-security) ---
        'a11y_img_alt' => ['label' => 'Image alt text', 'group' => 'Accessibility', 'type' => self::PASSIVE, 'category' => CheckCategory::ACCESSIBILITY],
        'a11y_html_lang' => ['label' => 'Document language', 'group' => 'Accessibility', 'type' => self::PASSIVE, 'category' => CheckCategory::ACCESSIBILITY],
        'a11y_link_text' => ['label' => 'Discernible link text', 'group' => 'Accessibility', 'type' => self::PASSIVE, 'category' => CheckCategory::ACCESSIBILITY],
        'a11y_form_labels' => ['label' => 'Form field labels', 'group' => 'Accessibility', 'type' => self::PASSIVE, 'category' => CheckCategory::ACCESSIBILITY],
        'a11y_headings' => ['label' => 'Heading structure', 'group' => 'Accessibility', 'type' => self::PASSIVE, 'category' => CheckCategory::ACCESSIBILITY],

        // --- Performance (non-security) ---
        'perf_page_weight' => ['label' => 'HTML page weight', 'group' => 'Performance', 'type' => self::PASSIVE, 'category' => CheckCategory::PERFORMANCE],
        'perf_dom_size' => ['label' => 'DOM size', 'group' => 'Performance', 'type' => self::PASSIVE, 'category' => CheckCategory::PERFORMANCE],
        'perf_render_blocking' => ['label' => 'Render-blocking resources', 'group' => 'Performance', 'type' => self::PASSIVE, 'category' => CheckCategory::PERFORMANCE],
        'perf_caching' => ['label' => 'Caching headers', 'group' => 'Performance', 'type' => self::PASSIVE, 'category' => CheckCategory::PERFORMANCE],

        // --- Best practices / reliability (non-security) ---
        'bp_https_redirect' => ['label' => 'HTTP → HTTPS redirect', 'group' => 'Best practices', 'type' => self::PASSIVE, 'category' => CheckCategory::BEST_PRACTICE],
        'bp_viewport' => ['label' => 'Mobile viewport', 'group' => 'Best practices', 'type' => self::PASSIVE, 'category' => CheckCategory::BEST_PRACTICE],
        'bp_charset' => ['label' => 'Character encoding', 'group' => 'Best practices', 'type' => self::PASSIVE, 'category' => CheckCategory::BEST_PRACTICE],
        'bp_doctype' => ['label' => 'HTML5 doctype', 'group' => 'Best practices', 'type' => self::PASSIVE, 'category' => CheckCategory::BEST_PRACTICE],
        'bp_favicon' => ['label' => 'Favicon', 'group' => 'Best practices', 'type' => self::PASSIVE, 'category' => CheckCategory::BEST_PRACTICE],
    ];

    /** @return array<string, array{label: string, group: string, type: string, category: string}> */
    public static function all(): array
    {
        return self::CHECKS;
    }

    public static function has(string $key): bool
    {
        return isset(self::CHECKS[$key]);
    }

    public static function label(string $key): string
    {
        return self::CHECKS[$key]['label'] ?? $key;
    }

    public static function isActive(string $key): bool
    {
        return (self::CHECKS[$key]['type'] ?? self::PASSIVE) === self::ACTIVE;
    }

    /** @return string[] every known check key */
    public static function keys(): array
    {
        return array_keys(self::CHECKS);
    }

    /** @return string[] keys of passive checks */
    public static function passiveKeys(): array
    {
        return array_keys(array_filter(self::CHECKS, fn ($m) => $m['type'] === self::PASSIVE));
    }

    public static function category(string $key): string
    {
        return self::CHECKS[$key]['category'] ?? CheckCategory::SECURITY;
    }

    /** @return string[] keys in the given category */
    public static function keysForCategory(string $category): array
    {
        return array_keys(array_filter(self::CHECKS, fn ($m) => $m['category'] === $category));
    }

    /** @return string[] security check keys */
    public static function securityKeys(): array
    {
        return self::keysForCategory(CheckCategory::SECURITY);
    }

    /** @return string[] repository code-scanning check keys */
    public static function codeKeys(): array
    {
        return self::keysForCategory(CheckCategory::CODE);
    }

    /** @return string[] passive security check keys */
    public static function passiveSecurityKeys(): array
    {
        return array_keys(array_filter(
            self::CHECKS,
            fn ($m) => $m['type'] === self::PASSIVE && $m['category'] === CheckCategory::SECURITY,
        ));
    }

    /** @return string[] all non-security, non-code (site-health) check keys */
    public static function healthKeys(): array
    {
        return array_keys(array_filter(self::CHECKS, fn ($m) => ! in_array($m['category'], [CheckCategory::SECURITY, CheckCategory::CODE], true)));
    }

    /**
     * The checks shown grouped for the scan-profile UI.
     *
     * @return array<string, array<string, array{label: string, group: string, type: string}>>
     */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::CHECKS as $key => $meta) {
            $out[$meta['group']][$key] = $meta;
        }

        return $out;
    }
}
