<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Finding;
use App\Models\Scan;
use App\Scanner\Checks\CheckCatalog;
use App\Scanner\Checks\ScanTemplate;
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

        $notes = self::skippedNotes($scan);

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
            isClean: $scan->status !== 'failed' && $findings->isEmpty() && $notes === [],
            worstSeverity: $worst ? ucfirst($worst->severity->value) : null,
            notes: $notes,
        );
    }

    public const CODE_SKIPPED_NOTE = 'Code checks skipped: no repository configured';

    /**
     * Notes on code checks the site explicitly asked for but that could not run
     * for want of a repository: template 'code', or 'custom' with a code key in
     * enabled_checks. Full/Everything (and custom with nothing selected, i.e.
     * "run everything") treat code checks as opportunistic -- they run only when
     * a repository is set -- so they get no note and can still be all clear.
     * Sites with no profile row (legacy) are not flagged either.
     *
     * @return string[]
     */
    public static function skippedNotes(Scan $scan): array
    {
        $site = $scan->site;
        $profile = $site?->settings;
        if ($profile === null || $site->repoSpec() !== null) {
            return [];
        }

        $codeKeys = CheckCatalog::codeKeys();
        $explicit = match (true) {
            $profile->scan_template === 'code' => true,
            ScanTemplate::isCustom($profile->scan_template) => array_intersect((array) ($profile->enabled_checks ?? []), $codeKeys) !== [],
            default => false,
        };
        if (! $explicit) {
            return [];
        }

        if (array_intersect((array) ($scan->checks_run ?? []), $codeKeys) !== []) {
            return [];
        }

        return [self::CODE_SKIPPED_NOTE];
    }
}
