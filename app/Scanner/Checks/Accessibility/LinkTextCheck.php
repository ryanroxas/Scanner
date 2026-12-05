<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Accessibility;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class LinkTextCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'a11y_link_text';
    }

    public function run(SiteTarget $target): array
    {
        // Links with an href but no discernible accessible name: no text, no
        // aria-label/title, and no child image to carry alt text.
        $empty = $this->document($this->fetch($target))->count(
            '//a[@href][not(normalize-space(.))][not(@aria-label)][not(@title)][not(.//img)]'
        );

        if ($empty === 0) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            "{$empty} link".($empty === 1 ? '' : 's').' with no discernible text (empty or icon-only)',
            ['count' => $empty],
            'link_text',
        )];
    }
}
