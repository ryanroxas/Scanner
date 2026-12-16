<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Code;

use App\Scanner\Code\TrivyException;
use App\Scanner\Code\TrivyReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrivyReportTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../../fixtures/trivy/'.$name);
    }

    public function test_parses_vulns_secrets_and_failed_misconfigs(): void
    {
        $report = TrivyReport::fromJson($this->fixture('full.json'));

        $this->assertCount(1, $report->vulnerabilities());
        $this->assertSame('composer.lock', $report->vulnerabilities()[0]['target']);
        $this->assertSame('CVE-2024-0001', $report->vulnerabilities()[0]['item']['VulnerabilityID']);

        $this->assertCount(1, $report->secrets());
        $this->assertSame('.env.example', $report->secrets()[0]['target']);
        $this->assertSame('aws-secret-access-key', $report->secrets()[0]['item']['RuleID']);

        $this->assertCount(1, $report->misconfigurations());
        $this->assertSame('Dockerfile', $report->misconfigurations()[0]['target']);
        $this->assertSame('DS002', $report->misconfigurations()[0]['item']['ID']);
    }

    /** @return array<string, array{string}> */
    public static function emptyFixtures(): array
    {
        return [
            'empty results' => ['empty-results.json'],
            'null results' => ['no-results-key.json'],
            'results key absent' => ['{"SchemaVersion":2}'],
            'result without arrays' => ['{"Results":[{"Target":"composer.lock","Class":"lang-pkgs"}]}'],
        ];
    }

    #[DataProvider('emptyFixtures')]
    public function test_missing_or_null_results_yields_empty_lists(string $input): void
    {
        $json = str_ends_with($input, '.json') ? $this->fixture($input) : $input;
        $report = TrivyReport::fromJson($json);

        $this->assertSame([], $report->vulnerabilities());
        $this->assertSame([], $report->secrets());
        $this->assertSame([], $report->misconfigurations());
    }

    public function test_invalid_json_throws(): void
    {
        $this->expectException(TrivyException::class);

        TrivyReport::fromJson('not json {');
    }

    public function test_non_object_json_throws(): void
    {
        $this->expectException(TrivyException::class);

        TrivyReport::fromJson('"hello"');
    }
}
