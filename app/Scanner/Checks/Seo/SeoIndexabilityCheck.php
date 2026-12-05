<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Catches the expensive mistake of a live page telling search engines not to
 * index it — via a meta robots tag or the X-Robots-Tag header.
 */
class SeoIndexabilityCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_indexability';
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->fetch($target);

        $metaRobots = strtolower((string) $this->document($response)->metaName('robots'));
        $headerRobots = strtolower(trim((string) $response->header('X-Robots-Tag')));

        $findings = [];

        if (str_contains($metaRobots, 'noindex')) {
            $findings[] = new FindingData($this->key(), Severity::Medium, 'Page is set to noindex via meta robots — it will be dropped from search results', ['meta_robots' => $metaRobots], 'meta_noindex');
        }

        if (str_contains($headerRobots, 'noindex')) {
            $findings[] = new FindingData($this->key(), Severity::Medium, 'Page is set to noindex via the X-Robots-Tag header', ['x_robots_tag' => $headerRobots], 'header_noindex');
        }

        return $findings;
    }
}
