<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\ExposedPathsCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExposedPathsCheckTest extends TestCase
{
    public function test_flags_exposed_env_as_critical(): void
    {
        Http::fake([
            'https://a.test/.env' => Http::response("APP_KEY=base64:xxx\nDB_PASSWORD=secret", 200),
            '*' => Http::response('Not Found', 404),
        ]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));
        $env = collect($findings)->firstWhere('identity', '.env');

        $this->assertNotNull($env);
        $this->assertSame(Severity::Critical, $env->severity);
    }

    public function test_no_findings_when_everything_404s(): void
    {
        Http::fake(['*' => Http::response('Not Found', 404)]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }

    public function test_ignores_html_soft_404_returned_with_200(): void
    {
        Http::fake(['*' => Http::response('<html><body>Page not found</body></html>', 200)]);

        $findings = (new ExposedPathsCheck(new Prober()))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }
}
