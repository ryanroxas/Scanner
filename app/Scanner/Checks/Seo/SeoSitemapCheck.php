<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class SeoSitemapCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_sitemap';
    }

    public function run(SiteTarget $target): array
    {
        $base = $this->baseUrl($target);
        $sitemap = $this->prober->fetch("{$base}/sitemap.xml");

        if (! $sitemap->successful()) {
            return [new FindingData($this->key(), Severity::Low, 'No XML sitemap found at /sitemap.xml', ['status' => $sitemap->status()], 'missing')];
        }

        $body = (string) $sitemap->body();
        if (! str_contains($body, '<urlset') && ! str_contains($body, '<sitemapindex')) {
            return [new FindingData($this->key(), Severity::Info, 'sitemap.xml exists but is not a valid XML sitemap', ['url' => "{$base}/sitemap.xml"], 'invalid')];
        }

        // Sitemap is valid; nudge if robots.txt does not advertise it.
        $robots = $this->prober->fetch("{$base}/robots.txt");
        if ($robots->successful() && stripos((string) $robots->body(), 'sitemap:') === false) {
            return [new FindingData($this->key(), Severity::Info, 'Sitemap is not referenced in robots.txt', ['url' => "{$base}/robots.txt"], 'not_in_robots')];
        }

        return [];
    }
}
