<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Severity;
use Illuminate\Support\Collection;

/**
 * Aggregates one site's security posture for its own dashboard. "Open" posture =
 * the findings of that site's most recent scan (its current state).
 */
class SiteDashboardData
{
    private const TREND_SCANS = 12;
    private const TOP_CATEGORIES = 6;
    private const RECENT = 8;

    /** @return array<string,mixed> */
    public static function build(Site $site): array
    {
        $latestScanId = Scan::query()->where('site_id', $site->id)->max('id');

        $open = $latestScanId === null
            ? collect()
            : Finding::query()->where('scan_id', $latestScanId)->whereNull('resolved_at')->get();

        $bySeverity = fn (Severity $s) => $open->where('severity', $s)->count();

        $severity = [
            'critical' => $bySeverity(Severity::Critical),
            'high' => $bySeverity(Severity::High),
            'medium' => $bySeverity(Severity::Medium),
            'low' => $bySeverity(Severity::Low),
            'info' => $bySeverity(Severity::Info),
        ];

        $categories = $open
            ->groupBy('check_key')
            ->map(fn (Collection $g, string $key) => ['key' => $key, 'count' => $g->count()])
            ->sortByDesc('count')
            ->take(self::TOP_CATEGORIES)
            ->values()
            ->all();

        $trend = Scan::query()
            ->where('site_id', $site->id)
            ->withCount('findings')
            ->orderByDesc('id')
            ->limit(self::TREND_SCANS)
            ->get()
            ->reverse()
            ->map(fn (Scan $s) => [
                'scan_id' => $s->id,
                'label' => $s->public_id,
                'total' => (int) $s->findings_count,
            ])
            ->values()
            ->all();

        $latestScan = $latestScanId === null ? null : Scan::find($latestScanId);

        return [
            'site' => $site,
            'stats' => [
                'open_findings' => $open->count(),
                'critical' => $severity['critical'],
                'high' => $severity['high'],
                'medium' => $severity['medium'],
                'low' => $severity['low'],
                'total_scans' => Scan::where('site_id', $site->id)->count(),
                'last_scan_at' => $latestScan?->finished_at ?? $latestScan?->created_at,
                'last_status' => $latestScan?->status,
            ],
            'severity' => $severity,
            'categories' => $categories,
            'trend' => $trend,
            'recent_scans' => Scan::where('site_id', $site->id)->latest()->limit(self::RECENT)->get(),
        ];
    }
}
