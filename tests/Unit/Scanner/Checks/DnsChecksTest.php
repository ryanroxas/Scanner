<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\DnsCaaCheck;
use App\Scanner\Checks\DnsEmailAuthCheck;
use App\Scanner\SiteTarget;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

class DnsChecksTest extends TestCase
{
    private function ids(array $findings): array
    {
        return array_map(fn ($f) => $f->identity, $findings);
    }

    public function test_email_auth_flags_missing_spf_and_dmarc(): void
    {
        $dns = new FakeDnsResolver(txt: []); // nothing published
        $findings = (new DnsEmailAuthCheck($dns))->run(new SiteTarget(1, 'https://www.a.test'));

        $this->assertEqualsCanonicalizing(['spf_missing', 'dmarc_missing'], $this->ids($findings));
    }

    public function test_email_auth_flags_dmarc_policy_none_only(): void
    {
        $dns = new FakeDnsResolver(txt: [
            'a.test' => ['v=spf1 -all'],
            '_dmarc.a.test' => ['v=DMARC1; p=none; rua=mailto:x@a.test'],
        ]);

        $findings = (new DnsEmailAuthCheck($dns))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['dmarc_policy_none'], $this->ids($findings));
    }

    public function test_email_auth_silent_when_spf_and_strict_dmarc_present(): void
    {
        $dns = new FakeDnsResolver(txt: [
            'a.test' => ['v=spf1 include:_spf.a.test -all'],
            '_dmarc.a.test' => ['v=DMARC1; p=reject'],
        ]);

        $this->assertSame([], (new DnsEmailAuthCheck($dns))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_caa_missing_is_flagged(): void
    {
        $dns = new FakeDnsResolver(caa: []);
        $findings = (new DnsCaaCheck($dns))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['missing'], $this->ids($findings));
    }

    public function test_caa_present_is_silent(): void
    {
        $dns = new FakeDnsResolver(caa: ['a.test' => ['0 issue "letsencrypt.org"']]);

        $this->assertSame([], (new DnsCaaCheck($dns))->run(new SiteTarget(1, 'https://a.test')));
    }
}
