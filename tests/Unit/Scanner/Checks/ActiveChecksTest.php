<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\OpenRedirectCheck;
use App\Scanner\Checks\ReflectedXssProbeCheck;
use App\Scanner\Checks\SensitivePathProbeCheck;
use App\Scanner\Prober;
use App\Scanner\SiteTarget;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ActiveChecksTest extends TestCase
{
    private function ids(array $findings): array
    {
        return array_map(fn ($f) => $f->identity, $findings);
    }

    public function test_open_redirect_detected_on_vulnerable_param(): void
    {
        Http::fake([
            '*next=*' => Http::response('', 302, ['Location' => 'https://rx-open-redirect-probe.example/evil']),
            '*' => Http::response('ok', 200),
        ]);

        $findings = (new OpenRedirectCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['next'], $this->ids($findings));
    }

    public function test_open_redirect_silent_when_no_external_redirect(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->assertSame([], (new OpenRedirectCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_reflected_xss_detected_when_marker_echoed_raw(): void
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            // Only the 'search' param reflects input unescaped.
            if (isset($q['search'])) {
                return Http::response('<p>'.$q['search'].'</p>', 200);
            }

            return Http::response('<p>nothing reflected</p>', 200);
        });

        $findings = (new ReflectedXssProbeCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['search'], $this->ids($findings));
    }

    public function test_reflected_xss_silent_when_input_is_encoded(): void
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $value = reset($q) ?: '';

            return Http::response('<p>'.htmlspecialchars((string) $value, ENT_QUOTES).'</p>', 200);
        });

        $this->assertSame([], (new ReflectedXssProbeCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_sensitive_path_probe_reports_reachable_file(): void
    {
        Http::fake([
            '*__rx_probe__*' => Http::response('', 404),
            '*backup.zip' => Http::response('PK'.str_repeat('x', 500), 200),
            '*' => Http::response('not found', 404),
        ]);

        $findings = (new SensitivePathProbeCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));

        $this->assertSame(['backup.zip'], $this->ids($findings));
    }

    public function test_sensitive_path_probe_ignores_catch_all_200(): void
    {
        // Every path (including the bogus baseline) returns the same SPA shell.
        Http::fake(['*' => Http::response('<html><body>app shell</body></html>', 200)]);

        $this->assertSame([], (new SensitivePathProbeCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }
}
