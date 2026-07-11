<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Checks\NpmAuditCheck;
use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\Package;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NpmAuditCheckTest extends TestCase
{
    use RefreshDatabase;

    private function check(Package ...$packages): NpmAuditCheck
    {
        $provider = new class(new Manifest($packages)) implements ManifestProvider
        {
            public function __construct(private Manifest $manifest) {}

            public function manifestFor(StoreTarget $target): ?Manifest
            {
                return $this->manifest;
            }
        };

        return new NpmAuditCheck(
            $provider,
            new AdvisoryRepository,
            new VersionMatcher(new ComposerVersionComparator, new NpmVersionComparator),
        );
    }

    private function seedNpmAdvisory(): void
    {
        Advisory::create([
            'source' => 'osv',
            'external_id' => 'GHSA-lodash',
            'ecosystem' => 'npm',
            'package' => 'lodash',
            'affected_ranges' => [['introduced' => '0', 'fixed' => '4.17.21', 'fixed_inclusive' => false]],
            'fixed_versions' => ['4.17.21'],
            'severity' => 'critical',
            'cvss' => null,
            'summary' => 'Prototype pollution',
            'references' => [],
            'synced_at' => now(),
        ]);
    }

    public function test_flags_vulnerable_npm_package(): void
    {
        $this->seedNpmAdvisory();

        $findings = $this->check(new Package(Ecosystem::Npm, 'lodash', '4.17.20'))
            ->run(new StoreTarget(7, 'https://shop.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('npm_audit', $findings[0]->checkKey);
        $this->assertSame('critical', $findings[0]->severity->value);
        $this->assertSame('lodash', $findings[0]->detail['package']);
    }

    public function test_patched_npm_version_not_flagged(): void
    {
        $this->seedNpmAdvisory();

        $findings = $this->check(new Package(Ecosystem::Npm, 'lodash', '4.17.21'))
            ->run(new StoreTarget(7, 'https://shop.test'));

        $this->assertSame([], $findings);
    }
}
