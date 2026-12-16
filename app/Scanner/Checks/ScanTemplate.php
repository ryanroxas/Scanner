<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

/**
 * Named scan profiles (Nessus-style policy templates) grounded in this scanner's
 * own check set. A site either uses a preset — whose check list is resolved
 * dynamically from the CheckCatalog, so new checks join the right preset
 * automatically — or 'custom', where the operator hand-picks checks.
 */
final class ScanTemplate
{
    public const CUSTOM = 'custom';

    public const DEFAULT = 'standard';

    /**
     * key => [label, description, active]. 'active' is a UI hint that the preset
     * includes active probes (which still require per-site authorisation to run).
     *
     * @var array<string, array{label: string, description: string, active: bool}>
     */
    private const TEMPLATES = [
        'lite' => [
            'label' => 'Lite',
            'description' => 'Fast security essentials — TLS, security headers, cookies, mixed content, server banner, security.txt.',
            'active' => false,
        ],
        'standard' => [
            'label' => 'Standard',
            'description' => 'Full passive security audit — every non-intrusive security check. Recommended baseline.',
            'active' => false,
        ],
        'full' => [
            'label' => 'Full',
            'description' => 'Every security check including active probes (open redirect, reflected-XSS, path brute-force), plus repository code checks when a source repository is set. Active probes still require authorization below.',
            'active' => true,
        ],
        'dependencies' => [
            'label' => 'Dependencies',
            'description' => 'Software composition only — Composer and npm advisory checks.',
            'active' => false,
        ],
        'code' => [
            'label' => 'Code',
            'description' => 'Repository only — Trivy dependencies, secrets and misconfiguration, plus Composer/npm advisories. Needs a source repository.',
            'active' => false,
        ],
        'seo' => [
            'label' => 'SEO',
            'description' => 'Discoverability only — title, meta description, canonical, social tags, indexability and sitemap.',
            'active' => false,
        ],
        'health' => [
            'label' => 'Site health',
            'description' => 'All non-security checks — SEO, accessibility, performance and best practices.',
            'active' => false,
        ],
        'everything' => [
            'label' => 'Everything',
            'description' => 'Every check in every category, security and site-health. Active probes still require authorization below.',
            'active' => true,
        ],
        'custom' => [
            'label' => 'Custom',
            'description' => 'Hand-pick individual checks below.',
            'active' => false,
        ],
    ];

    /** @return array<string, array{label: string, description: string, active: bool}> */
    public static function all(): array
    {
        return self::TEMPLATES;
    }

    /** @return string[] every selectable template key (including custom) */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    public static function has(string $key): bool
    {
        return isset(self::TEMPLATES[$key]);
    }

    public static function isCustom(?string $key): bool
    {
        return $key === null || $key === self::CUSTOM;
    }

    public static function label(?string $key): string
    {
        return self::TEMPLATES[$key]['label'] ?? 'Custom';
    }

    /**
     * The check keys a preset runs. Not for 'custom' (whose keys live in the
     * site's enabled_checks). Resolved from the catalog so presets stay current.
     *
     * @return string[]
     */
    public static function checksFor(string $key): array
    {
        return match ($key) {
            'lite' => ['tls_config', 'security_headers', 'cookie_flags', 'mixed_content', 'server_banner', 'security_txt'],
            'standard' => CheckCatalog::passiveSecurityKeys(),
            'full' => array_merge(CheckCatalog::securityKeys(), CheckCatalog::codeKeys()),
            'dependencies' => ['composer_audit', 'npm_audit'],
            'code' => [...CheckCatalog::codeKeys(), 'composer_audit', 'npm_audit'],
            'seo' => CheckCatalog::keysForCategory(CheckCategory::SEO),
            'accessibility' => CheckCatalog::keysForCategory(CheckCategory::ACCESSIBILITY),
            'performance' => CheckCatalog::keysForCategory(CheckCategory::PERFORMANCE),
            'health' => CheckCatalog::healthKeys(),
            'everything' => CheckCatalog::keys(),
            default => CheckCatalog::keys(),
        };
    }
}
