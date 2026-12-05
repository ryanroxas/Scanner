<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\Seo\SeoCanonicalCheck;
use App\Scanner\Checks\Seo\SeoIndexabilityCheck;
use App\Scanner\Checks\Seo\SeoMetaDescriptionCheck;
use App\Scanner\Checks\Seo\SeoSitemapCheck;
use App\Scanner\Checks\Seo\SeoSocialCheck;
use App\Scanner\Checks\Seo\SeoTitleCheck;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoChecksTest extends TestCase
{
    private function ids(array $findings): array
    {
        return array_map(fn ($f) => $f->identity, $findings);
    }

    public function test_title_missing_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<html><body>no head</body></html>')]);
        $f = (new SeoTitleCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));
        $this->assertSame(['missing'], $this->ids($f));
        $this->assertSame(Severity::Medium, $f[0]->severity);
    }

    public function test_title_good_length_is_clean(): void
    {
        Http::fake(['*' => Http::response('<html><head><title>A perfectly reasonable page title</title></head></html>')]);
        $this->assertSame([], (new SeoTitleCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_meta_description_missing_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<html><head><title>x</title></head></html>')]);
        $this->assertSame(['missing'], $this->ids((new SeoMetaDescriptionCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'))));
    }

    public function test_canonical_present_is_clean(): void
    {
        Http::fake(['*' => Http::response('<html><head><link rel="canonical" href="https://a.test/"></head></html>')]);
        $this->assertSame([], (new SeoCanonicalCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }

    public function test_social_missing_og_image_is_low(): void
    {
        Http::fake(['*' => Http::response('<html><head><meta property="og:title" content="x"></head></html>')]);
        $f = (new SeoSocialCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));
        $ids = $this->ids($f);
        $this->assertContains('og_image', $ids);
        $this->assertNotContains('og_title', $ids); // present → not flagged
    }

    public function test_indexability_flags_meta_noindex(): void
    {
        Http::fake(['*' => Http::response('<html><head><meta name="robots" content="noindex, nofollow"></head></html>')]);
        $f = (new SeoIndexabilityCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));
        $this->assertContains('meta_noindex', $this->ids($f));
        $this->assertSame(Severity::Medium, $f[0]->severity);
    }

    public function test_sitemap_missing_is_flagged(): void
    {
        Http::fake(['*/sitemap.xml' => Http::response('nope', 404), '*' => Http::response('ok')]);
        $f = (new SeoSitemapCheck(new Prober))->run(new SiteTarget(1, 'https://a.test'));
        $this->assertSame(['missing'], $this->ids($f));
    }

    public function test_sitemap_valid_and_in_robots_is_clean(): void
    {
        Http::fake([
            '*/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset><url><loc>https://a.test/</loc></url></urlset>'),
            '*/robots.txt' => Http::response("User-agent: *\nSitemap: https://a.test/sitemap.xml"),
            '*' => Http::response('ok'),
        ]);
        $this->assertSame([], (new SeoSitemapCheck(new Prober))->run(new SiteTarget(1, 'https://a.test')));
    }
}
