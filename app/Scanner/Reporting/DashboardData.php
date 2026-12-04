<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Scanner\Severity;
use Illuminate\Support\Collection;

/**
 * Aggregates the security posture shown on the home dashboard.
 *
 * "Open" posture = the findings of the most recent scan per store (a store's
 * current state), never superseded findings from older scans.
 */
class DashboardData
{
    private const TREND_SCANS = 12;
    private const TOP_CATEGORIES = 6;
    private const RECENT = 8;

    /** @return array<string,mixed> */
    public static function build(): array
    {
        $latestScanIds = Scan::query()
            ->selectRaw('MAX(id) as id')
            ->groupBy('store_id')
            ->pluck('id');

        $open = Finding::query()
            ->whereIn('scan_id', $latestScanIds)
            ->whereNull('resolved_at')
            ->get();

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

        $advisorySyncedAt = Advisory::max('synced_at');
        $advisorySyncedAt = $advisorySyncedAt ? \Illuminate\Support\Carbon::parse($advisorySyncedAt) : null;
        $staleDays = (int) config('scanner.advisory_staleness_days', 3);

        $trend = Scan::query()
            ->withCount('findings')
            ->orderByDesc('id')
            ->limit(self::TREND_SCANS)
            ->get()
            ->reverse()
            ->map(fn (Scan $s) => [
                'scan_id' => $s->id,
                'label' => '#'.$s->id,
                'total' => (int) $s->findings_count,
            ])
            ->values()
            ->all();

        return [
            'stats' => [
                'stores' => Store::count(),
                'open_findings' => $open->count(),
                'critical' => $severity['critical'],
                'high' => $severity['high'],
                'medium' => $severity['medium'],
                'low' => $severity['low'],
                'advisories' => Advisory::count(),
                'advisory_synced_at' => $advisorySyncedAt,
                'advisory_fresh' => $advisorySyncedAt !== null
                    && $advisorySyncedAt->greaterThan(now()->subDays($staleDays)),
            ],
            'severity' => $severity,
            'categories' => $categories,
            'trend' => $trend,
            'advisories' => Advisory::query()
                ->orderByDesc('synced_at')
                ->orderByDesc('id')
                ->limit(self::RECENT)
                ->get(),
            'recent_scans' => Scan::with('store')->latest()->limit(self::RECENT)->get(),
        ];
    }
}
