<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs `trivy fs` offline against the workspace. One run is shared per
 * workspace — including a failed one, which is rethrown rather than retried.
 */
final class ProcessTrivyScanner implements TrivyScanner
{
    private const STDERR_LIMIT = 2048;

    public function __construct(
        private readonly string $binary = 'trivy',
        private readonly int $timeoutSeconds = 300,
        private readonly string $cacheDir = '',
    ) {}

    public function scan(RepoWorkspace $ws): TrivyReport
    {
        /** @var array{report: ?TrivyReport, error: ?Throwable} $outcome */
        $outcome = $ws->memo('trivy', function () use ($ws): array {
            try {
                return ['report' => $this->run($ws), 'error' => null];
            } catch (Throwable $e) {
                return ['report' => null, 'error' => $e];
            }
        });

        if ($outcome['error'] !== null) {
            throw $outcome['error'];
        }

        return $outcome['report'];
    }

    private function run(RepoWorkspace $ws): TrivyReport
    {
        $argv = [
            $this->binary, 'fs',
            '--scanners', 'vuln,secret,misconfig',
            '--format', 'json',
            '--quiet',
            '--skip-db-update', '--skip-java-db-update', '--skip-check-update',
            '--offline-scan',
            // Scan-time cache stays in memory so concurrent workers never write
            // to the shared cache dir; only the DB is read from it.
            '--cache-backend', 'memory',
            // Trivy's own default (5m) would otherwise cap the configured timeout.
            '--timeout', "{$this->timeoutSeconds}s",
            '--cache-dir', $this->cacheDir,
            $ws->path,
        ];

        try {
            $result = Process::timeout($this->timeoutSeconds)->run($argv);
        } catch (Throwable $e) {
            throw new TrivyException('trivy could not run: '.$e->getMessage(), 0, $e);
        }

        if (! $result->successful()) {
            throw new TrivyException(sprintf(
                'trivy failed (exit %s): %s',
                $result->exitCode() ?? '?',
                substr(trim($result->errorOutput()), 0, self::STDERR_LIMIT),
            ));
        }

        return TrivyReport::fromJson($result->output());
    }
}
