<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Scanner\Severity;
use Illuminate\Support\Carbon;

class ReportBuilder
{
    /** @var string[] */
    private const COVERAGE_GAPS = [
        'A01 Broken Access Control — requires authenticated testing',
        'A03 Injection — requires active payload testing',
        'A04 Insecure Design & business logic — requires manual review',
        'A08/A09 Security logging & alerting — requires internal visibility',
        'A10 Server-Side Request Forgery & exceptional conditions — requires active testing',
    ];

    public function build(Scan $scan): ReportData
    {
        $site = $scan->site;
        $findings = $scan->findings()->get();

        $previous = Scan::query()
            ->where('site_id', $scan->site_id)
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->where('id', '<', $scan->id)
            ->orderByDesc('id')
            ->first();

        $currentFingerprints = array_flip($findings->pluck('fingerprint')->all());
        $previousFindings = $previous ? $previous->findings()->get() : collect();
        $previousFingerprints = array_flip($previousFindings->pluck('fingerprint')->all());

        $newFindings = $findings
            ->filter(fn (Finding $f) => ! isset($previousFingerprints[$f->fingerprint]))
            ->map(fn (Finding $f) => ['title' => $f->title, 'severity' => $f->severity->value])
            ->values()->all();

        $checksRun = $scan->checks_run;
        $erroredChecks = array_flip($findings
            ->filter(fn (Finding $f) => $f->severity === Severity::Error)
            ->pluck('check_key')->all());
        $ranCleanly = $checksRun === null
            ? fn (string $key): bool => true
            : fn (string $key): bool => in_array($key, $checksRun, true) && ! isset($erroredChecks[$key]);

        $resolvedFindings = $previousFindings
            ->filter(fn (Finding $f) => ! isset($currentFingerprints[$f->fingerprint]) && $ranCleanly((string) $f->check_key))
            ->map(fn (Finding $f) => ['title' => $f->title, 'severity' => $f->severity->value])
            ->values()->all();

        $grouped = [];
        foreach (Severity::cases() as $severity) {
            $rows = $findings->filter(fn (Finding $f) => $f->severity === $severity)->values()->all();
            if ($rows !== []) {
                $grouped[$severity->value] = $rows;
            }
        }

        $worst = $findings
            ->filter(fn (Finding $f) => $f->severity !== Severity::Error)
            ->sortByDesc(fn (Finding $f) => $f->severity->rank())
            ->first();

        $latestSync = Advisory::max('synced_at');
        $threshold = Carbon::now()->subDays((int) config('scanner.advisory_staleness_days', 3));
        $advisoryStale = $latestSync === null || Carbon::parse($latestSync)->lt($threshold);

        return new ReportData(
            site: $site,
            scan: $scan,
            status: (string) $scan->status,
            summaryCounts: (array) ($scan->summary_counts ?? []),
            groupedFindings: $grouped,
            newFindings: $newFindings,
            resolvedFindings: $resolvedFindings,
            advisoryStale: $advisoryStale,
            coverageGaps: self::COVERAGE_GAPS,
            isClean: $scan->status !== 'failed' && $findings->isEmpty(),
            worstSeverity: $worst ? ucfirst($worst->severity->value) : null,
        );
    }
}
