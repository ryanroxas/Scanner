<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class SeoSocialCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_social';
    }

    public function run(SiteTarget $target): array
    {
        $doc = $this->document($this->fetch($target));
        $findings = [];

        if ($doc->metaProperty('og:title') === null) {
            $findings[] = new FindingData($this->key(), Severity::Info, 'No Open Graph title (og:title) for link previews', ['url' => $target->url], 'og_title');
        }

        if ($doc->metaProperty('og:image') === null) {
            $findings[] = new FindingData($this->key(), Severity::Low, 'No Open Graph image (og:image) — shared links show no preview image', ['url' => $target->url], 'og_image');
        }

        if ($doc->metaName('twitter:card') === null && $doc->metaProperty('twitter:card') === null) {
            $findings[] = new FindingData($this->key(), Severity::Info, 'No Twitter card metadata', ['url' => $target->url], 'twitter_card');
        }

        return $findings;
    }
}
