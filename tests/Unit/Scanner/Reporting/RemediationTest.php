<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Reporting;

use App\Scanner\Reporting\Remediation;
use PHPUnit\Framework\TestCase;

class RemediationTest extends TestCase
{
    public function test_maps_known_check_keys(): void
    {
        $this->assertStringContainsStringIgnoringCase('header', Remediation::for('security_headers'));
        $this->assertStringContainsStringIgnoringCase('cookie', Remediation::for('cookie_flags'));
        $this->assertStringContainsStringIgnoringCase('upgrade', Remediation::for('composer_audit'));
        $this->assertStringContainsStringIgnoringCase('upgrade', Remediation::for('npm_audit'));
    }

    public function test_unknown_key_gets_generic_fallback(): void
    {
        $generic = Remediation::for('something_new');
        $this->assertNotSame('', $generic);
        $this->assertStringContainsStringIgnoringCase('review', $generic);
    }
}
