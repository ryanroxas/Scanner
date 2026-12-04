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
     * key => [label, group, type]. Order here is the order shown in the UI.
     *
     * @var array<string, array{label: string, group: string, type: string}>
     */
    private const CHECKS = [
        'tls_config' => ['label' => 'TLS configuration', 'group' => 'Transport', 'type' => self::PASSIVE],
        'tls_certificate' => ['label' => 'TLS certificate expiry & chain', 'group' => 'Transport', 'type' => self::PASSIVE],
        'security_headers' => ['label' => 'Security response headers', 'group' => 'Headers', 'type' => self::PASSIVE],
        'cookie_flags' => ['label' => 'Cookie flags', 'group' => 'Headers', 'type' => self::PASSIVE],
        'cors_config' => ['label' => 'CORS misconfiguration', 'group' => 'Headers', 'type' => self::PASSIVE],
        'server_banner' => ['label' => 'Server / version banner disclosure', 'group' => 'Headers', 'type' => self::PASSIVE],
        'mixed_content' => ['label' => 'Mixed content (http on https)', 'group' => 'Content', 'type' => self::PASSIVE],
        'subresource_integrity' => ['label' => 'Subresource Integrity (SRI)', 'group' => 'Content', 'type' => self::PASSIVE],
        'security_txt' => ['label' => 'security.txt & robots.txt', 'group' => 'Content', 'type' => self::PASSIVE],
        'exposed_paths' => ['label' => 'Exposed sensitive paths', 'group' => 'Content', 'type' => self::PASSIVE],
        'directory_listing' => ['label' => 'Directory listing enabled', 'group' => 'Content', 'type' => self::PASSIVE],
        'dns_email_auth' => ['label' => 'DNS email auth (SPF / DMARC)', 'group' => 'DNS', 'type' => self::PASSIVE],
        'dns_caa' => ['label' => 'DNS CAA record', 'group' => 'DNS', 'type' => self::PASSIVE],
        'composer_audit' => ['label' => 'Composer dependency advisories', 'group' => 'Dependencies', 'type' => self::PASSIVE],
        'npm_audit' => ['label' => 'npm dependency advisories', 'group' => 'Dependencies', 'type' => self::PASSIVE],
        'payment_page' => ['label' => 'Payment / checkout page hardening', 'group' => 'Content', 'type' => self::PASSIVE],
        'open_redirect' => ['label' => 'Open redirect probe', 'group' => 'Active probes', 'type' => self::ACTIVE],
        'reflected_xss' => ['label' => 'Reflected-XSS marker probe', 'group' => 'Active probes', 'type' => self::ACTIVE],
        'path_probe' => ['label' => 'Sensitive-path probe', 'group' => 'Active probes', 'type' => self::ACTIVE],
    ];

    /** @return array<string, array{label: string, group: string, type: string}> */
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
