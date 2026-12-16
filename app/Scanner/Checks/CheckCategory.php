<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

/**
 * The domains a check belongs to. Drives the scan-profile grouping, the preset
 * templates, and the sectioned scan report. 'security' is the original scanner;
 * the rest are non-security "site health" domains.
 */
final class CheckCategory
{
    public const SECURITY = 'security';

    public const CODE = 'code';

    public const PERFORMANCE = 'performance';

    public const SEO = 'seo';

    public const ACCESSIBILITY = 'accessibility';

    public const BEST_PRACTICE = 'best_practice';

    /**
     * key => [label, blurb, accent hex]. Order here is report + UI order.
     *
     * @var array<string, array{label: string, blurb: string, accent: string}>
     */
    private const META = [
        self::SECURITY => ['label' => 'Security', 'blurb' => 'Vulnerabilities, exposure and transport hardening.', 'accent' => '#ef4444'],
        self::CODE => ['label' => 'Code', 'blurb' => "Dependencies, secrets and misconfiguration in the site's repository.", 'accent' => '#f43f5e'],
        self::PERFORMANCE => ['label' => 'Performance', 'blurb' => 'Speed, caching, compression and page weight.', 'accent' => '#f59e0b'],
        self::SEO => ['label' => 'SEO', 'blurb' => 'Discoverability, indexing and social metadata.', 'accent' => '#0ea5e9'],
        self::ACCESSIBILITY => ['label' => 'Accessibility', 'blurb' => 'Barriers for assistive technology and keyboard users.', 'accent' => '#8b5cf6'],
        self::BEST_PRACTICE => ['label' => 'Best practices', 'blurb' => 'Correctness, reliability and web hygiene.', 'accent' => '#10b981'],
    ];

    /** @return string[] category keys in display order */
    public static function keys(): array
    {
        return array_keys(self::META);
    }

    public static function has(string $key): bool
    {
        return isset(self::META[$key]);
    }

    public static function label(string $key): string
    {
        return self::META[$key]['label'] ?? ucfirst($key);
    }

    public static function blurb(string $key): string
    {
        return self::META[$key]['blurb'] ?? '';
    }

    public static function accent(string $key): string
    {
        return self::META[$key]['accent'] ?? '#a1a1aa';
    }

    public static function isSecurity(string $key): bool
    {
        return $key === self::SECURITY;
    }
}
