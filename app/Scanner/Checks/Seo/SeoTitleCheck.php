<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class SeoTitleCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_title';
    }

    public function run(SiteTarget $target): array
    {
        $title = $this->document($this->fetch($target))->title();

        if ($title === null) {
            return [new FindingData($this->key(), Severity::Medium, 'Page has no <title> tag', ['url' => $target->url], 'missing')];
        }

        $len = mb_strlen($title);

        if ($len < 10) {
            return [new FindingData($this->key(), Severity::Low, 'Page title is very short', ['title' => $title, 'length' => $len], 'short')];
        }

        if ($len > 60) {
            return [new FindingData($this->key(), Severity::Info, 'Page title may be truncated in search results (over 60 characters)', ['title' => $title, 'length' => $len], 'long')];
        }

        return [];
    }
}
