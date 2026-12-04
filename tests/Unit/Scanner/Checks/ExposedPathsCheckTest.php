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
    // A generic SPA/app-shell page a catch-all site serves (with 200) for every
    // unknown path — crucially WITHOUT the words "not found".
    private const SPA_SHELL = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Shop</title></head><body><div id="app">loading your store…</div><script src="/static/app.js"></script></body></html>';

    public function test_flags_exposed_env_as_critical(): void
    {
        Http::fake([
            'https://a.test/.env' => Http::response("APP_KEY=base64:xxx\nDB_PASSWORD=secret", 200),
            '*' => Http::response('Not Found', 404),
        ]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));
        $env = collect($findings)->firstWhere('identity', '.env');

        $this->assertNotNull($env);
        $this->assertSame(Severity::Critical, $env->severity);
    }

    public function test_no_findings_when_everything_404s(): void
    {
        Http::fake(['*' => Http::response('Not Found', 404)]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }

    public function test_ignores_html_soft_404_returned_with_200(): void
    {
        Http::fake(['*' => Http::response('<html><body>Page not found</body></html>', 200)]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }

    /**
     * Regression: a SPA / catch-all site answers EVERY path with a 200 app
     * shell that never says "not found". The old check treated "not a 404" as
     * "file exists" and invented a storm of critical/high findings.
     */
    public function test_ignores_spa_catch_all_that_returns_200_shell_for_every_path(): void
    {
        Http::fake(['*' => Http::response(self::SPA_SHELL, 200)]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }

    /**
     * On the same catch-all site, a genuinely exposed file whose body matches
     * its signature must still be flagged — the baseline guard must not suppress
     * real exposures.
     */
    public function test_flags_real_exposure_even_when_site_is_a_catch_all(): void
    {
        Http::fake([
            'https://a.test/.git/HEAD' => Http::response("ref: refs/heads/main\n", 200),
            '*' => Http::response(self::SPA_SHELL, 200),
        ]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));

        $git = collect($findings)->firstWhere('identity', '.git/HEAD');
        $this->assertNotNull($git, 'real .git/HEAD exposure should be flagged');
        $this->assertSame(Severity::Critical, $git->severity);
        $this->assertNull(
            collect($findings)->firstWhere('identity', 'composer.lock'),
            'catch-all shell paths must not be flagged'
        );
    }

    /**
     * A 200 whose body does not look like the sensitive file (e.g. an HTML page
     * where .env should be key=value text) is not an exposure.
     */
    public function test_requires_body_to_match_the_path_signature(): void
    {
        Http::fake([
            'https://a.test/.env' => Http::response('<html><body>welcome</body></html>', 200),
            '*' => Http::response('Not Found', 404),
        ]);

        $findings = (new ExposedPathsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));

        $this->assertSame([], $findings);
    }
}
