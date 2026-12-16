<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\Code\CodeDependenciesCheck;
use App\Scanner\Checks\Code\CodeMisconfigCheck;
use App\Scanner\Checks\Code\CodeSecretsCheck;
use App\Scanner\Code\RepoWorkspace;
use App\Scanner\Code\TrivyReport;
use App\Scanner\Code\TrivyScanner;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use PHPUnit\Framework\TestCase;

class CodeChecksTest extends TestCase
{
    private function scanner(string $fixture): TrivyScanner
    {
        $json = (string) file_get_contents(__DIR__.'/../../../fixtures/trivy/'.$fixture);

        return new class($json) implements TrivyScanner
        {
            public function __construct(private string $json) {}

            public function scan(RepoWorkspace $ws): TrivyReport
            {
                return TrivyReport::fromJson($this->json);
            }
        };
    }

    private function target(): SiteTarget
    {
        return new SiteTarget(1, 'https://example.com', new RepoWorkspace('/tmp/x'));
    }

    public function test_not_applicable_without_workspace(): void
    {
        $s = $this->scanner('full.json');
        $bare = new SiteTarget(1, 'https://example.com');
        foreach ([new CodeDependenciesCheck($s), new CodeSecretsCheck($s), new CodeMisconfigCheck($s)] as $c) {
            $this->assertFalse($c->appliesTo($bare));
            $this->assertTrue($c->appliesTo($this->target()));
        }
    }

    public function test_dependency_finding_fields_and_severity_map(): void
    {
        $f = (new CodeDependenciesCheck($this->scanner('full.json')))->run($this->target());
        $this->assertCount(1, $f);
        $this->assertSame('code_dependencies', $f[0]->checkKey);
        $this->assertSame(Severity::High, $f[0]->severity);
        $this->assertSame('Vulnerable dependency: acme/lib 1.0.0 (CVE-2024-0001)', $f[0]->title);
        $this->assertSame('composer.lock|acme/lib|1.0.0|CVE-2024-0001', $f[0]->identity);
        $this->assertSame([
            'target' => 'composer.lock', 'package' => 'acme/lib', 'installed_version' => '1.0.0',
            'fixed_version' => '1.0.1', 'vulnerability_id' => 'CVE-2024-0001', 'title' => 'Example vuln',
            'primary_url' => 'https://avd.aquasec.com/nvd/cve-2024-0001',
        ], $f[0]->detail);

        $this->assertSame(Severity::Critical, CodeDependenciesCheck::severityOf('CRITICAL'));
        $this->assertSame(Severity::Info, CodeDependenciesCheck::severityOf('UNKNOWN'));
        $this->assertSame(Severity::Info, CodeDependenciesCheck::severityOf(null));
    }

    public function test_secret_finding_never_contains_secret(): void
    {
        $f = (new CodeSecretsCheck($this->scanner('secret-aws.json')))->run($this->target());
        $this->assertCount(1, $f);
        $this->assertSame(Severity::Critical, $f[0]->severity);
        $this->assertSame('Secret committed: AWS Secret Access Key in config/aws.php:7', $f[0]->title);
        $this->assertSame('config/aws.php|aws-secret-access-key|7', $f[0]->identity);
        $this->assertSame('AWS_…', $f[0]->detail['redacted']);
        $this->assertSame(['file', 'line', 'rule_id', 'category', 'redacted'], array_keys($f[0]->detail));
        $blob = $f[0]->title.json_encode($f[0]->detail).$f[0]->identity;
        $this->assertStringNotContainsString('wJalrXUtnFEMI', $blob);
    }

    public function test_secret_with_missing_fields_does_not_crash(): void
    {
        $s = new class implements TrivyScanner
        {
            public function scan(RepoWorkspace $ws): TrivyReport
            {
                return TrivyReport::fromJson('{"Results":[{"Target":"a","Secrets":[{}]},{"Target":"b","Vulnerabilities":[{}],"Misconfigurations":[{"Status":"FAIL"}]}]}');
            }
        };
        $t = $this->target();
        $this->assertSame('…', (new CodeSecretsCheck($s))->run($t)[0]->detail['redacted']);
        $this->assertCount(1, (new CodeDependenciesCheck($s))->run($t));
        $m = (new CodeMisconfigCheck($s))->run($t);
        $this->assertNull($m[0]->detail['line']);
        $this->assertSame('b||', $m[0]->identity);
    }

    public function test_identities_stable_across_runs(): void
    {
        foreach (['full.json'] as $fx) {
            foreach ([CodeDependenciesCheck::class, CodeSecretsCheck::class, CodeMisconfigCheck::class] as $cls) {
                $a = array_map(fn ($f) => $f->identity, (new $cls($this->scanner($fx)))->run($this->target()));
                $b = array_map(fn ($f) => $f->identity, (new $cls($this->scanner($fx)))->run($this->target()));
                $this->assertNotEmpty($a);
                $this->assertSame($a, $b);
            }
        }
    }

    public function test_misconfig_only_failures(): void
    {
        $f = (new CodeMisconfigCheck($this->scanner('full.json')))->run($this->target());
        $this->assertCount(1, $f);
        $this->assertSame(Severity::High, $f[0]->severity);
        $this->assertSame('Misconfiguration: Image user should not be root (DS002) in Dockerfile', $f[0]->title);
        $this->assertSame('Dockerfile|DS002|1', $f[0]->identity);
        $this->assertSame([
            'file' => 'Dockerfile', 'line' => 1, 'id' => 'DS002', 'title' => 'Image user should not be root',
            'resolution' => 'Add USER', 'primary_url' => 'https://avd.aquasec.com/misconfig/ds002',
        ], $f[0]->detail);
    }
}
