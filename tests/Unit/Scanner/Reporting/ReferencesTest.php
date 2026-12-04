<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Reporting;

use App\Models\Advisory;
use App\Models\Finding;
use App\Scanner\Reporting\References;
use App\Scanner\Severity;
use PHPUnit\Framework\TestCase;

class ReferencesTest extends TestCase
{
    public function test_config_checks_map_to_authoritative_public_links(): void
    {
        foreach (['security_headers', 'cookie_flags', 'exposed_paths', 'tls_config', 'payment_page_csp'] as $key) {
            $refs = References::for($key);
            $this->assertNotEmpty($refs, "expected references for {$key}");
            foreach ($refs as $ref) {
                $this->assertArrayHasKey('label', $ref);
                $this->assertStringStartsWith('https://', $ref['url']);
            }
        }
    }

    public function test_unknown_check_has_no_references(): void
    {
        $this->assertSame([], References::for('not_a_real_check'));
    }

    public function test_builds_nvd_link_for_a_cve_id(): void
    {
        $this->assertSame(
            'https://nvd.nist.gov/vuln/detail/CVE-2024-1234',
            References::advisoryUrl('CVE-2024-1234')
        );
    }

    public function test_builds_github_advisory_link_for_a_ghsa_id(): void
    {
        $this->assertSame(
            'https://github.com/advisories/GHSA-aaaa-bbbb-cccc',
            References::advisoryUrl('GHSA-aaaa-bbbb-cccc')
        );
    }

    public function test_finding_with_advisory_surfaces_the_cve_as_a_reference(): void
    {
        $advisory = new Advisory([
            'source' => 'osv',
            'external_id' => 'CVE-2024-9999',
            'references' => ['https://example.test/advisory'],
        ]);

        $finding = new Finding(['check_key' => 'composer_audit', 'severity' => Severity::High->value]);
        $finding->setRelation('advisory', $advisory);

        $refs = References::forFinding($finding);
        $labels = array_column($refs, 'label');
        $urls = array_column($refs, 'url');

        $this->assertContains('CVE-2024-9999', $labels);
        $this->assertContains('https://nvd.nist.gov/vuln/detail/CVE-2024-9999', $urls);
    }

    public function test_config_finding_without_advisory_uses_the_static_map(): void
    {
        $finding = new Finding(['check_key' => 'security_headers', 'severity' => Severity::High->value]);

        $refs = References::forFinding($finding);

        $this->assertNotEmpty($refs);
        $this->assertSame(References::for('security_headers'), $refs);
    }
}
