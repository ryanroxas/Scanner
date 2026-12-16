<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Scan;
use App\Scanner\Checks\CheckCatalog;
use App\Scanner\Checks\CheckCategory;
use App\Scanner\Severity;

/**
 * Builds the sectioned scan report: one section per check category, each with a
 * 0-100 score, a letter grade, a severity breakdown and its findings, plus an
 * overall score across the categories that were actually scanned.
 */
class ScanReportData
{
    /** Points deducted from a section's score per finding, by severity. */
    private const WEIGHTS = [
        'critical' => 25,
        'high' => 15,
        'medium' => 8,
        'low' => 4,
        'info' => 1,
        'error' => 10,
    ];

    /** @return array<string,mixed> */
    public static function build(Scan $scan): array
    {
        $findings = $scan->findings()->with('advisory')->get()
            ->sortByDesc(fn ($f) => $f->severity->rank())
            ->values();

        $byCategory = $findings->groupBy(fn ($f) => CheckCatalog::category($f->check_key));
        $ran = collect($scan->checks_run ?? []);
        $ranByCategory = $ran->groupBy(fn ($key) => CheckCatalog::category($key));

        $sections = [];
        $scannedScores = [];

        foreach (CheckCategory::keys() as $cat) {
            $catFindings = ($byCategory[$cat] ?? collect())->values();
            $ranKeys = ($ranByCategory[$cat] ?? collect())->values();
            $scanned = $ranKeys->isNotEmpty() || $catFindings->isNotEmpty();

            $breakdown = [];
            foreach (Severity::cases() as $sev) {
                $n = $catFindings->where('severity', $sev)->count();
                if ($n > 0) {
                    $breakdown[$sev->value] = $n;
                }
            }

            $score = $scanned ? self::score($catFindings->all()) : null;
            if ($score !== null) {
                $scannedScores[] = $score;
            }

            $sections[] = [
                'key' => $cat,
                'label' => CheckCategory::label($cat),
                'blurb' => CheckCategory::blurb($cat),
                'accent' => CheckCategory::accent($cat),
                'scanned' => $scanned,
                'checks_run' => $ranKeys->count(),
                'issues' => $catFindings->count(),
                'score' => $score,
                'grade' => $score === null ? null : self::grade($score),
                'breakdown' => $breakdown,
                'findings' => $catFindings,
            ];
        }

        $overall = empty($scannedScores) ? null : (int) round(array_sum($scannedScores) / count($scannedScores));

        return [
            'scan' => $scan,
            'notes' => ReportBuilder::skippedNotes($scan),
            'overall_score' => $overall,
            'overall_grade' => $overall === null ? null : self::grade($overall),
            'total_issues' => $findings->where('severity', '!=', Severity::Error)->count(),
            'sections' => $sections,
        ];
    }

    /** @param  \App\Models\Finding[]  $findings */
    private static function score(array $findings): int
    {
        $penalty = 0;
        foreach ($findings as $f) {
            $penalty += self::WEIGHTS[$f->severity->value] ?? 5;
        }

        return max(0, 100 - $penalty);
    }

    public static function grade(int $score): string
    {
        return match (true) {
            $score >= 90 => 'A',
            $score >= 80 => 'B',
            $score >= 70 => 'C',
            $score >= 60 => 'D',
            default => 'F',
        };
    }
}
