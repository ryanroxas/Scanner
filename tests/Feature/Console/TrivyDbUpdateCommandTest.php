<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class TrivyDbUpdateCommandTest extends TestCase
{
    public function test_db_update_runs_trivy_download(): void
    {
        config([
            'scanner.trivy.binary' => '/usr/local/bin/trivy',
            'scanner.trivy.cache_dir' => '/tmp/trivy-cache-test',
        ]);
        Process::fake(['*' => Process::result(output: 'downloaded')]);

        $this->artisan('scanner:trivy-db-update')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
            '/usr/local/bin/trivy', 'image',
            '--download-db-only',
            '--cache-dir', '/tmp/trivy-cache-test',
        ] && $process->timeout === 600);
        Process::assertRanTimes(fn (): bool => true, 1);
    }

    public function test_db_update_fails_on_nonzero_exit(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'FATAL db download failed: timeout', exitCode: 1)]);

        $this->artisan('scanner:trivy-db-update')
            ->expectsOutputToContain('db download failed: timeout')
            ->assertFailed();
    }
}
