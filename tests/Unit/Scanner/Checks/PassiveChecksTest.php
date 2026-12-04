<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\CorsConfigCheck;
use App\Scanner\Checks\DirectoryListingCheck;
use App\Scanner\Checks\MixedContentCheck;
use App\Scanner\Checks\SecurityTxtCheck;
use App\Scanner\Checks\ServerBannerCheck;
use App\Scanner\Checks\SubresourceIntegrityCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PassiveChecksTest extends TestCase
{
    private function ids(array $findings): array
    {
        return array_map(fn ($f) => $f->identity, $findings);
    }

    public function test_mixed_content_flags_http_subresources_on_https_page(): void
    {
        Http::fake(['*' => Http::response(
            '<script src="http://cdn.evil/a.js"></script><img src="http://x/i.png"><img src="https://x/safe.png">',
            200,
        )]);

        $findings = (new MixedContentCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));
        $ids = $this->ids($findings);

        $this->assertContains('script', $ids);
        $this->assertContains('image', $ids);
        $script = collect($findings)->firstWhere('identity', 'script');
        $this->assertSame(Severity::High, $script->severity);
    }

    public function test_mixed_content_silent_when_page_is_http(): void
    {
        Http::fake(['*' => Http::response('<script src="http://cdn/a.js"></script>', 200)]);

        $this->assertSame([], (new MixedContentCheck(new Prober))->run(new SiteTarget(1, 'http://a.test')));
    }

    public function test_sri_flags_cross_origin_script_without_integrity(): void
    {
        Http::fake(['*' => Http::response(
            '<script src="https://cdn.other.com/a.js"></script>'
            .'<script src="https://a.test/local.js"></script>'
            .'<script src="https://cdn.other.com/safe.js" integrity="sha256-abc"></script>',
            200,
        )]);

        $findings = (new SubresourceIntegrityCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertCount(1, $findings);
        $this->assertSame('script', $findings[0]->identity);
        $this->assertSame(['https://cdn.other.com/a.js'], $findings[0]->detail['urls']);
    }

    public function test_cors_wildcard_is_flagged(): void
    {
        Http::fake(['*' => Http::response('ok', 200, ['Access-Control-Allow-Origin' => '*'])]);

        $findings = (new CorsConfigCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['wildcard'], $this->ids($findings));
    }

    public function test_cors_credentialed_reflection_is_high(): void
    {
        Http::fake(['*' => Http::response('ok', 200, [
            'Access-Control-Allow-Origin' => 'https://rx-scanner-cors-probe.example',
            'Access-Control-Allow-Credentials' => 'true',
        ])]);

        $findings = (new CorsConfigCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame('reflect_credentialed', $findings[0]->identity);
        $this->assertSame(Severity::High, $findings[0]->severity);
    }

    public function test_server_banner_flags_version_and_powered_by(): void
    {
        Http::fake(['*' => Http::response('ok', 200, [
            'Server' => 'nginx/1.18.0',
            'X-Powered-By' => 'PHP/8.1.2',
        ])]);

        $ids = $this->ids((new ServerBannerCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));

        $this->assertContains('server', $ids);
        $this->assertContains('x-powered-by', $ids);
    }

    public function test_server_banner_ignores_versionless_server_header(): void
    {
        Http::fake(['*' => Http::response('ok', 200, ['Server' => 'cloudflare'])]);

        $this->assertSame([], (new ServerBannerCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_security_txt_missing_is_flagged(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $findings = (new SecurityTxtCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['missing'], $this->ids($findings));
    }

    public function test_security_txt_present_is_silent(): void
    {
        Http::fake([
            '*/.well-known/security.txt' => Http::response("Contact: mailto:sec@a.test\n", 200),
            '*' => Http::response('', 404),
        ]);

        $this->assertSame([], (new SecurityTxtCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_directory_listing_detected(): void
    {
        Http::fake([
            '*/uploads/' => Http::response('<html><title>Index of /uploads</title></html>', 200),
            '*' => Http::response('nothing here', 200),
        ]);

        $findings = (new DirectoryListingCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['listing:/uploads/'], $this->ids($findings));
    }
}
