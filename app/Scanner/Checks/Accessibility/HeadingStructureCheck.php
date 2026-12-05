<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Accessibility;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class HeadingStructureCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'a11y_headings';
    }

    public function run(SiteTarget $target): array
    {
        $h1 = $this->document($this->fetch($target))->count('//h1');

        if ($h1 === 1) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            $h1 === 0
                ? 'Page has no <h1> heading'
                : "Page has {$h1} <h1> headings (expected exactly one)",
            ['h1_count' => $h1],
            'headings',
        )];
    }
}
