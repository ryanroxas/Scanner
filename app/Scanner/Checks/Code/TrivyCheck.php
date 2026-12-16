<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Code;

use App\Scanner\Code\TrivyReport;
use App\Scanner\Code\TrivyScanner;
use App\Scanner\Contracts\Check;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

abstract class TrivyCheck implements Check
{
    public function __construct(protected TrivyScanner $trivy) {}

    public function appliesTo(SiteTarget $target): bool
    {
        return $target->workspace !== null;
    }

    protected function report(SiteTarget $target): TrivyReport
    {
        return $this->trivy->scan($target->workspace);
    }

    public static function severityOf(mixed $severity): Severity
    {
        return match (strtoupper(is_string($severity) ? $severity : '')) {
            'CRITICAL' => Severity::Critical,
            'HIGH' => Severity::High,
            'MEDIUM' => Severity::Medium,
            'LOW' => Severity::Low,
            default => Severity::Info,
        };
    }

    /** Scalar field as string; missing or non-scalar becomes ''. */
    protected static function str(array $item, string $key): string
    {
        $v = $item[$key] ?? null;

        return is_scalar($v) ? (string) $v : '';
    }

    /** Scalar field as string, or null when absent/empty. */
    protected static function strOrNull(array $item, string $key): ?string
    {
        $v = self::str($item, $key);

        return $v === '' ? null : $v;
    }
}
