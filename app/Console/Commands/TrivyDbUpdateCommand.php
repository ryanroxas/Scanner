<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Refreshes Trivy's vulnerability DB in the shared cache. Scans run with
 * --skip-db-update / --offline-scan, so this is the only thing that downloads
 * it. Only the vulnerability DB is fetched: misconfiguration checks use the
 * bundle embedded in the binary and the Java DB is not needed.
 */
class TrivyDbUpdateCommand extends Command
{
    private const TIMEOUT_SECONDS = 600;

    private const STDERR_LIMIT = 2048;

    protected $signature = 'scanner:trivy-db-update';

    protected $description = 'Download/refresh the Trivy vulnerability database into the scanner cache';

    public function handle(): int
    {
        $cacheDir = (string) config('scanner.trivy.cache_dir');

        $this->info("Updating Trivy DB in {$cacheDir}...");

        $result = Process::timeout(self::TIMEOUT_SECONDS)->run([
            (string) config('scanner.trivy.binary', 'trivy'), 'image',
            '--download-db-only',
            '--cache-dir', $cacheDir,
        ]);

        if (! $result->successful()) {
            $this->error(sprintf(
                'Trivy DB update failed (exit %s): %s',
                $result->exitCode() ?? '?',
                substr(trim($result->errorOutput()), 0, self::STDERR_LIMIT),
            ));

            return self::FAILURE;
        }

        $this->info('Trivy DB is up to date.');

        return self::SUCCESS;
    }
}
