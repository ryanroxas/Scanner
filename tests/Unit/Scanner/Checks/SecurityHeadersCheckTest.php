<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\SecurityHeadersCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHeadersCheckTest extends TestCase
{
    private function runCheck(array $headers): array
    {
        Http::fake(['*' => Http::response('ok', 200, $headers)]);
        $check = new SecurityHeadersCheck(new Prober);

        return $check->run(new StoreTarget(1, 'https://a.test'));
    }

    public function test_flags_all_missing_headers(): void
    {
        $findings = $this->runCheck([]); // no security headers at all
        $keys = array_map(fn ($f) => $f->identity, $findings);

        $this->assertContains('hsts', $keys);
        $this->assertContains('csp', $keys);
        $this->assertContains('x_frame_options', $keys);
        $this->assertContains('x_content_type_options', $keys);
        $this->assertContains('referrer_policy', $keys);
    }

    public function test_hsts_is_high_severity(): void
    {
        $findings = $this->runCheck([]);
        $hsts = collect($findings)->firstWhere('identity', 'hsts');

        $this->assertSame(Severity::High, $hsts->severity);
    }

    public function test_no_x_frame_options_finding_when_csp_frame_ancestors_present(): void
    {
        $findings = $this->runCheck([
            'Content-Security-Policy' => "frame-ancestors 'none'",
        ]);
        $keys = array_map(fn ($f) => $f->identity, $findings);

        $this->assertNotContains('x_frame_options', $keys);
        $this->assertNotContains('csp', $keys);
        $this->assertContains('hsts', $keys);
    }

    public function test_no_findings_when_all_headers_present(): void
    {
        $findings = $this->runCheck([
            'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
            'Content-Security-Policy' => "default-src 'self'",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);

        $this->assertSame([], $findings);
    }
}
