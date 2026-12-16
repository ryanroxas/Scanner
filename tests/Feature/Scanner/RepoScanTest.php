<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Advisory;
use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Checks\CheckCatalog;
use App\Scanner\Checks\Code\CodeDependenciesCheck;
use App\Scanner\Checks\Code\CodeMisconfigCheck;
use App\Scanner\Checks\Code\CodeSecretsCheck;
use App\Scanner\Checks\ComposerAuditCheck;
use App\Scanner\Checks\NpmAuditCheck;
use App\Scanner\Code\RepoCloneException;
use App\Scanner\Code\RepoCloner;
use App\Scanner\Code\RepoSpec;
use App\Scanner\Code\RepoWorkspace;
use App\Scanner\Code\RepoWorkspaceManager;
use App\Scanner\Code\TrivyReport;
use App\Scanner\Code\TrivyScanner;
use App\Scanner\Contracts\Check;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanCompleted;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\RepoManifestProvider;
use App\Scanner\ScanRunner;
use App\Scanner\SiteTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class RepoScanTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $manifests;

    /** @var object{calls:int, files:array<string,string>, throw:?\Throwable} */
    private object $cloner;

    /** @var object{calls:int, sawDir:?bool} */
    private object $trivy;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = bin2hex(random_bytes(6));
        $this->base = sys_get_temp_dir().'/repo-scan-test-'.$suffix;
        $this->manifests = sys_get_temp_dir().'/repo-scan-manifests-'.$suffix;
        config([
            'scanner.repo.workspace_path' => $this->base,
            'scanner.manifest_path' => $this->manifests,
        ]);

        $this->cloner = new class implements RepoCloner
        {
            public int $calls = 0;

            /** @var array<string,string> */
            public array $files = ['README.md' => '# app'];

            public ?\Throwable $throw = null;

            public function clone(RepoSpec $spec, string $dest): void
            {
                $this->calls++;
                if ($this->throw) {
                    throw $this->throw;
                }
                mkdir($dest, 0777, true);
                foreach ($this->files as $name => $contents) {
                    file_put_contents($dest.'/'.$name, $contents);
                }
            }
        };
        $this->app->instance(RepoCloner::class, $this->cloner);

        $this->trivy = new class implements TrivyScanner
        {
            public int $calls = 0;

            public ?bool $sawDir = null;

            public function scan(RepoWorkspace $ws): TrivyReport
            {
                $this->calls++;
                $this->sawDir = is_dir($ws->path);

                return $ws->memo('trivy', fn () => TrivyReport::fromJson(
                    (string) file_get_contents(base_path('tests/fixtures/trivy/full.json')),
                ));
            }
        };
        $this->app->instance(TrivyScanner::class, $this->trivy);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        File::deleteDirectory($this->manifests);
        parent::tearDown();
    }

    private function site(?string $template, bool $repo = true): Site
    {
        $site = Site::create(array_filter([
            'name' => 'Shop',
            'primary_url' => 'https://shop.test',
            'repo_url' => $repo ? 'https://github.com/acme/app.git' : null,
            'repo_token' => $repo ? 'ghp_SuperSecretToken123' : null,
        ]));

        if ($template !== null) {
            $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => $template]);
        }

        return $site->fresh();
    }

    /** @return Check[] */
    private function codeChecks(): array
    {
        return [
            app(CodeDependenciesCheck::class),
            app(CodeSecretsCheck::class),
            app(CodeMisconfigCheck::class),
        ];
    }

    private function runner(array $checks): ScanRunner
    {
        return new ScanRunner($checks, app(RepoWorkspaceManager::class));
    }

    private function scan(Site $site, ScanRunner $runner): Scan
    {
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        return $runner->run(new SiteTarget($site->id, $site->primary_url), $scan)->fresh();
    }

    private function workspaceDir(Scan $scan): string
    {
        return $this->base.'/'.$scan->id;
    }

    public function test_repo_less_site_skips_code_checks(): void
    {
        $site = $this->site(null, repo: false);

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame(0, $this->cloner->calls);
        $this->assertSame(0, $this->trivy->calls);
        $this->assertSame([], array_intersect($scan->checks_run, CheckCatalog::codeKeys()));
        $this->assertSame('completed', $scan->status);
    }

    public function test_site_with_repo_runs_code_checks_and_cleans_up(): void
    {
        $site = $this->site('code');

        // Resolve through the container so the binding wires in the workspace manager.
        $scan = $this->scan($site, app(ScanRunner::class));

        $this->assertSame(1, $this->cloner->calls);
        $this->assertTrue($this->trivy->sawDir);
        $this->assertSame('completed', $scan->status);
        foreach (CheckCatalog::codeKeys() as $key) {
            $this->assertContains($key, $scan->checks_run);
            $this->assertTrue($scan->findings()->where('check_key', $key)->exists(), "{$key} finding");
        }
        $this->assertDirectoryDoesNotExist($this->workspaceDir($scan));
    }

    public function test_site_without_settings_but_with_repo_clones(): void
    {
        $site = $this->site(null);

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame(1, $this->cloner->calls);
        $this->assertEqualsCanonicalizing(CheckCatalog::codeKeys(), $scan->checks_run);
    }

    public function test_clone_failure_records_error_per_code_check_and_skips(): void
    {
        Log::spy();
        $this->cloner->throw = new RepoCloneException('Repository clone failed: fatal: repository not found');
        $site = $this->site('code');

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertSame(0, $this->trivy->calls);
        $this->assertEqualsCanonicalizing(CheckCatalog::codeKeys(), $scan->checks_run);
        $this->assertSame(3, $scan->findings()->count());
        $this->assertSame(3, $scan->summary_counts['error']);

        foreach (CheckCatalog::codeKeys() as $key) {
            $finding = $scan->findings()->firstWhere('check_key', $key);
            $this->assertSame('error', $finding->severity->value);
            $this->assertSame("Repository could not be cloned — {$key} could not run", $finding->title);
            $this->assertSame(['error' => 'Repository clone failed: fatal: repository not found'], $finding->detail);
            $this->assertSame(sha1("{$key}|https://shop.test|repo_unreachable"), $finding->fingerprint);
        }

        Log::shouldHaveReceived('warning')->with('Scanner repository clone failed', [
            'site' => $site->id,
            'error' => 'Repository clone failed: fatal: repository not found',
        ])->once();
        $this->assertDirectoryDoesNotExist($this->workspaceDir($scan));
    }

    public function test_clone_failure_only_reports_code_checks_that_would_run(): void
    {
        $this->cloner->throw = new RepoCloneException('nope');
        $site = $this->site(null);
        $site->settings()->create(['enabled' => true, 'frequency' => 'daily', 'scan_template' => 'custom', 'enabled_checks' => ['code_secrets']]);
        $site = $site->fresh();

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame(['code_secrets'], $scan->checks_run);
        $this->assertSame(1, $scan->findings()->count());
    }

    public function test_standard_template_never_clones(): void
    {
        $site = $this->site('standard');

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame(0, $this->cloner->calls);
        $this->assertSame([], array_intersect($scan->checks_run, CheckCatalog::codeKeys()));
    }

    public function test_sbom_audit_alone_never_clones(): void
    {
        $site = $this->site('custom');
        $site->settings->update(['enabled_checks' => ['composer_audit', 'npm_audit']]);
        $site = $site->fresh();

        $this->scan($site, $this->runner([...$this->codeChecks(), app(ComposerAuditCheck::class)]));

        $this->assertSame(0, $this->cloner->calls);
    }

    private function seedOrmAdvisory(): void
    {
        Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-orm',
            'ecosystem' => 'composer',
            'package' => 'acme/orm',
            'affected_ranges' => [['introduced' => '1.0.0', 'fixed' => '1.5.0', 'fixed_inclusive' => false]],
            'fixed_versions' => ['1.5.0'],
            'severity' => 'high',
            'cvss' => null,
            'summary' => 'SQL injection',
            'references' => ['https://example.test/orm'],
            'synced_at' => now(),
        ]);
    }

    public function test_composer_audit_uses_clone_lockfile(): void
    {
        $this->seedOrmAdvisory();
        $this->cloner->files['composer.lock'] = json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]);
        $site = $this->site('code');

        $this->assertInstanceOf(RepoManifestProvider::class, app(ManifestProvider::class));

        $scan = $this->scan($site, $this->runner([...$this->codeChecks(), app(ComposerAuditCheck::class)]));

        $finding = $scan->findings()->firstWhere('check_key', 'composer_audit');
        $this->assertNotNull($finding);
        $this->assertSame('acme/orm', $finding->detail['package']);
        $this->assertSame('1.2.0', $finding->detail['version']);
    }

    public function test_failed_clone_does_not_resolve_audit_findings_from_the_previous_clone(): void
    {
        $this->seedOrmAdvisory();
        $this->cloner->files['composer.lock'] = json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]);
        $site = $this->site('code');
        $checks = [...$this->codeChecks(), app(ComposerAuditCheck::class), app(NpmAuditCheck::class)];

        $first = $this->scan($site, $this->runner($checks));
        $this->assertTrue($first->findings()->where('check_key', 'composer_audit')->where('severity', '!=', 'error')->exists());

        $this->cloner->throw = new RepoCloneException('Repository clone failed: timeout');
        $second = $this->scan($site, $this->runner($checks));

        $this->assertSame('completed_with_errors', $second->status);
        foreach (['composer_audit', 'npm_audit'] as $key) {
            $this->assertContains($key, $second->checks_run);
            $finding = $second->findings()->firstWhere('check_key', $key);
            $this->assertNotNull($finding, "{$key} error finding");
            $this->assertSame('error', $finding->severity->value);
            $this->assertSame("Repository could not be cloned — {$key} could not run", $finding->title);
            $this->assertSame(sha1("{$key}|https://shop.test|repo_unreachable"), $finding->fingerprint);
        }
        $this->assertSame(5, $second->summary_counts['error']);

        $resolved = array_column((new ReportBuilder)->build($second)->resolvedFindings, 'title');
        $this->assertSame([], array_filter($resolved, fn ($t) => str_contains($t, 'acme/orm')));
        $this->assertSame([], $resolved);
    }

    public function test_audits_without_any_manifest_do_not_run(): void
    {
        $site = $this->site('standard');

        $scan = $this->scan($site, $this->runner([...$this->codeChecks(), app(ComposerAuditCheck::class), app(NpmAuditCheck::class)]));

        $this->assertSame(0, $this->cloner->calls);
        $this->assertSame('completed', $scan->status);
        $this->assertNotContains('composer_audit', $scan->checks_run);
        $this->assertNotContains('npm_audit', $scan->checks_run);
        $this->assertSame(0, $scan->findings()->count());
    }

    public function test_audits_with_a_staged_manifest_still_run_without_a_clone(): void
    {
        $site = $this->site('standard');
        File::ensureDirectoryExists($this->manifests.'/'.$site->id);
        file_put_contents($this->manifests.'/'.$site->id.'/composer.lock', json_encode(['packages' => []]));

        $scan = $this->scan($site, $this->runner([app(ComposerAuditCheck::class)]));

        $this->assertContains('composer_audit', $scan->checks_run);
    }

    public function test_switching_to_a_template_without_code_checks_does_not_resolve_dependency_findings(): void
    {
        $this->seedOrmAdvisory();
        $this->cloner->files['composer.lock'] = json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]);
        $site = $this->site('full');
        $checks = [...$this->codeChecks(), app(ComposerAuditCheck::class), app(NpmAuditCheck::class)];

        $first = $this->scan($site, $this->runner($checks));
        $this->assertTrue($first->findings()->where('check_key', 'composer_audit')->exists());

        $site->settings->update(['scan_template' => 'standard']);
        $second = $this->scan($site->fresh(), $this->runner($checks));

        $this->assertSame(1, $this->cloner->calls);
        $this->assertNotContains('composer_audit', $second->checks_run);
        $resolved = array_column((new ReportBuilder)->build($second)->resolvedFindings, 'title');
        $this->assertSame([], array_filter($resolved, fn ($t) => str_contains($t, 'acme/orm')));
    }

    public function test_clone_failing_with_invalid_argument_yields_error_findings(): void
    {
        $this->cloner->throw = new InvalidArgumentException('Invalid branch name');
        $site = $this->site('code');

        $scan = $this->scan($site, $this->runner($this->codeChecks()));

        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertSame(3, $scan->findings()->where('severity', 'error')->count());
        $this->assertStringContainsString('Invalid branch name', $scan->findings()->first()->detail['error']);
        $this->assertDirectoryDoesNotExist($this->workspaceDir($scan));
    }

    public function test_manifest_provider_falls_back_to_staged_manifest_without_clone_lockfile(): void
    {
        File::ensureDirectoryExists($this->manifests.'/42');
        file_put_contents($this->manifests.'/42/composer.lock', json_encode([
            'packages' => [['name' => 'staged/pkg', 'version' => '2.0.0']],
        ]));
        $ws = $this->base.'/ws';
        File::ensureDirectoryExists($ws);

        $provider = app(ManifestProvider::class);

        $staged = $provider->manifestFor(new SiteTarget(42, 'https://shop.test'));
        $this->assertSame('staged/pkg', $staged->packages[0]->name);

        $viaWorkspace = $provider->manifestFor(new SiteTarget(42, 'https://shop.test', new RepoWorkspace($ws)));
        $this->assertSame('staged/pkg', $viaWorkspace->packages[0]->name);

        file_put_contents($ws.'/package-lock.json', json_encode([
            'packages' => ['' => [], 'node_modules/left-pad' => ['version' => '1.0.0']],
        ]));
        $fromClone = $provider->manifestFor(new SiteTarget(42, 'https://shop.test', new RepoWorkspace($ws)));
        $this->assertSame(['left-pad'], array_map(fn ($p) => $p->name, $fromClone->packages));
    }

    public function test_manifest_provider_ignores_symlinked_lockfiles(): void
    {
        $ws = $this->base.'/ws';
        File::ensureDirectoryExists($ws);
        $outside = $this->base.'/outside.lock';
        file_put_contents($outside, json_encode(['packages' => [['name' => 'evil/pkg', 'version' => '1.0.0']]]));
        symlink($outside, $ws.'/composer.lock');

        $manifest = app(ManifestProvider::class)->manifestFor(new SiteTarget(43, 'https://shop.test', new RepoWorkspace($ws)));

        // No real lockfile in the clone and nothing staged → fallback returns null.
        $this->assertNull($manifest);
    }

    public function test_workspace_deleted_when_a_check_throws(): void
    {
        $throwing = new class implements Check
        {
            public function key(): string
            {
                return 'code_secrets';
            }

            public function appliesTo(SiteTarget $target): bool
            {
                return $target->workspace !== null;
            }

            public function run(SiteTarget $target): array
            {
                throw new RuntimeException('boom');
            }
        };
        $site = $this->site('code');

        $scan = $this->scan($site, $this->runner([app(CodeDependenciesCheck::class), $throwing]));

        $this->assertSame('completed_with_errors', $scan->status);
        $this->assertSame(1, $this->cloner->calls);
        $this->assertDirectoryDoesNotExist($this->workspaceDir($scan));
    }

    public function test_workspace_deleted_when_scan_completed_listener_throws(): void
    {
        Event::listen(ScanCompleted::class, function () {
            throw new RuntimeException('listener boom');
        });
        $site = $this->site('code');
        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        try {
            $this->runner($this->codeChecks())->run(new SiteTarget($site->id, $site->primary_url), $scan);
            $this->fail('expected listener exception');
        } catch (RuntimeException $e) {
            $this->assertSame('listener boom', $e->getMessage());
        }

        $this->assertSame(1, $this->cloner->calls);
        $this->assertDirectoryDoesNotExist($this->workspaceDir($scan));
    }
}
