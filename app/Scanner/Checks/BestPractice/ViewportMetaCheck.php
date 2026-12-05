<?php

declare(strict_types=1);

namespace App\Scanner\Checks\BestPractice;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class ViewportMetaCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'bp_viewport';
    }

    public function run(SiteTarget $target): array
    {
        if ($this->document($this->fetch($target))->metaName('viewport') !== null) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            'No viewport meta tag — the page will not adapt to mobile screens',
            ['url' => $target->url],
            'viewport',
        )];
    }
}
