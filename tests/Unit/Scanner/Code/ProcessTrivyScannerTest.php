<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Code;

use App\Scanner\Code\ProcessTrivyScanner;
use App\Scanner\Code\RepoWorkspace;
use App\Scanner\Code\TrivyException;
use App\Scanner\Code\TrivyScanner;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ProcessTrivyScannerTest extends TestCase
{
    private function scanner(): ProcessTrivyScanner
    {
        return new ProcessTrivyScanner('trivy', 300, '/var/cache/trivy');
    }

    private function fullJson(): string
    {
        return (string) file_get_contents(__DIR__.'/../../../fixtures/trivy/full.json');
    }

    public function test_runs_trivy_once_per_workspace(): void
    {
        Process::fake(['*' => Process::result($this->fullJson())]);
        $ws = new RepoWorkspace('/work/repo');
        $scanner = $this->scanner();

        $first = $scanner->scan($ws);
        $second = $scanner->scan($ws);

        $this->assertSame($first, $second);
        $this->assertCount(1, $first->vulnerabilities());
        Process::assertRanTimes(fn () => true, 1);
        Process::assertRan(function (PendingProcess $p) {
            $argv = $p->command;

            return $argv === [
                'trivy', 'fs', '--scanners', 'vuln,secret,misconfig', '--format', 'json', '--quiet',
                '--skip-db-update', '--skip-java-db-update', '--skip-check-update', '--offline-scan',
                '--cache-backend', 'memory', '--timeout', '300s',
                '--cache-dir', '/var/cache/trivy', '/work/repo',
            ] && $p->timeout === 300;
        });
    }

    public function test_nonzero_exit_throws_trivy_exception(): void
    {
        Process::fake(['*' => Process::result('', 'FATAL db missing', 2)]);

        try {
            $this->scanner()->scan(new RepoWorkspace('/work/repo'));
            $this->fail('Expected TrivyException');
        } catch (TrivyException $e) {
            $this->assertStringContainsString('exit 2', $e->getMessage());
            $this->assertStringContainsString('FATAL db missing', $e->getMessage());
        }
    }

    public function test_failed_run_is_memoised_and_rethrown_without_rerunning(): void
    {
        Process::fake(['*' => Process::result('', 'boom', 1)]);
        $ws = new RepoWorkspace('/work/repo');
        $scanner = $this->scanner();

        $errors = [];
        foreach ([1, 2, 3] as $_) {
            try {
                $scanner->scan($ws);
            } catch (TrivyException $e) {
                $errors[] = $e;
            }
        }

        $this->assertCount(3, $errors);
        $this->assertSame($errors[0], $errors[1]);
        $this->assertSame($errors[0], $errors[2]);
        Process::assertRanTimes(fn () => true, 1);
    }

    public function test_error_message_truncates_stderr_and_omits_stdout(): void
    {
        Process::fake(['*' => Process::result(str_repeat('S', 50000), str_repeat('E', 10000), 1)]);

        try {
            $this->scanner()->scan(new RepoWorkspace('/work/repo'));
            $this->fail('Expected TrivyException');
        } catch (TrivyException $e) {
            $this->assertLessThan(2300, strlen($e->getMessage()));
            $this->assertStringNotContainsString('SSSS', $e->getMessage());
        }
    }

    public function test_invalid_json_from_successful_run_throws(): void
    {
        Process::fake(['*' => Process::result('garbage')]);

        $this->expectException(TrivyException::class);
        $this->scanner()->scan(new RepoWorkspace('/work/repo'));
    }

    public function test_container_binds_scanner_interface(): void
    {
        $this->assertInstanceOf(ProcessTrivyScanner::class, $this->app->make(TrivyScanner::class));
    }
}
