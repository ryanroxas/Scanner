<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class SeoMetaDescriptionCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_meta_description';
    }

    public function run(SiteTarget $target): array
    {
        $desc = $this->document($this->fetch($target))->metaName('description');

        if ($desc === null) {
            return [new FindingData($this->key(), Severity::Low, 'Page has no meta description', ['url' => $target->url], 'missing')];
        }

        $len = mb_strlen($desc);

        if ($len < 50) {
            return [new FindingData($this->key(), Severity::Info, 'Meta description is shorter than recommended (under 50 characters)', ['length' => $len], 'short')];
        }

        if ($len > 160) {
            return [new FindingData($this->key(), Severity::Info, 'Meta description may be truncated in search results (over 160 characters)', ['length' => $len], 'long')];
        }

        return [];
    }
}
