<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Checks\ComposerAuditCheck;
use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Sbom\Package;
use App\Scanner\SiteTarget;
use App\Scanner\Versions\ComposerVersionComparator;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\NpmVersionComparator;
use App\Scanner\Versions\VersionMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComposerAuditCheckTest extends TestCase
{
    use RefreshDatabase;

    private function matcher(): VersionMatcher
    {
        return new VersionMatcher(new ComposerVersionComparator, new NpmVersionComparator);
    }

    private function providerFor(Package ...$packages): ManifestProvider
    {
        return new class(new Manifest($packages)) implements ManifestProvider
        {
            public function __construct(private Manifest $manifest) {}

            public function manifestFor(SiteTarget $target): ?Manifest
            {
                return $this->manifest;
            }
        };
    }

    private function seedAdvisory(): Advisory
    {
        return Advisory::create([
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

    public function test_flags_a_vulnerable_composer_package_and_links_the_advisory(): void
    {
        $advisory = $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Composer, 'acme/orm', '1.2.0')),
            new AdvisoryRepository,
            $this->matcher(),
        );

        $findings = $check->run(new SiteTarget(7, 'https://shop.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('composer_audit', $findings[0]->checkKey);
        $this->assertSame('high', $findings[0]->severity->value);
        $this->assertSame($advisory->id, $findings[0]->advisoryId);
        $this->assertSame('acme/orm', $findings[0]->detail['package']);
        $this->assertSame('1.2.0', $findings[0]->detail['version']);
        $this->assertSame('GHSA-orm', $findings[0]->detail['advisory']);
        $this->assertStringContainsString('acme/orm', $findings[0]->title);
    }

    public function test_does_not_flag_a_patched_version(): void
    {
        $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Composer, 'acme/orm', '1.5.0')), // == fixed, exclusive
            new AdvisoryRepository,
            $this->matcher(),
        );

        $this->assertSame([], $check->run(new SiteTarget(7, 'https://shop.test')));
    }

    public function test_ignores_npm_packages(): void
    {
        $this->seedAdvisory();
        $check = new ComposerAuditCheck(
            $this->providerFor(new Package(Ecosystem::Npm, 'acme/orm', '1.2.0')),
            new AdvisoryRepository,
            $this->matcher(),
        );

        $this->assertSame([], $check->run(new SiteTarget(7, 'https://shop.test')));
    }

    public function test_null_manifest_yields_no_findings(): void
    {
        $this->seedAdvisory();
        $provider = new class implements ManifestProvider
        {
            public function manifestFor(SiteTarget $target): ?Manifest
            {
                return null;
            }
        };
        $check = new ComposerAuditCheck($provider, new AdvisoryRepository, $this->matcher());

        $this->assertSame([], $check->run(new SiteTarget(7, 'https://shop.test')));
    }

    public function test_does_not_apply_without_a_manifest_and_reads_the_manifest_once_per_target(): void
    {
        $provider = new class implements ManifestProvider
        {
            public int $calls = 0;

            public ?Manifest $manifest = null;

            public function manifestFor(SiteTarget $target): ?Manifest
            {
                $this->calls++;

                return $this->manifest;
            }
        };
        $check = new ComposerAuditCheck($provider, new AdvisoryRepository, $this->matcher());

        $none = new SiteTarget(7, 'https://shop.test');
        $this->assertFalse($check->appliesTo($none));
        $this->assertSame([], $check->run($none));
        $this->assertSame(1, $provider->calls);

        $provider->manifest = new Manifest([]);
        $some = new SiteTarget(7, 'https://shop.test');
        $this->assertTrue($check->appliesTo($some));
        $check->run($some);
        $this->assertSame(2, $provider->calls);
    }
}
