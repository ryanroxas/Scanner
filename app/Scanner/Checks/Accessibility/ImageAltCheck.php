<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Accessibility;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class ImageAltCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'a11y_img_alt';
    }

    public function run(SiteTarget $target): array
    {
        $doc = $this->document($this->fetch($target));
        $missing = $doc->count('//img[not(@alt)]');

        if ($missing === 0) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            $missing >= 5 ? Severity::Medium : Severity::Low,
            "{$missing} image".($missing === 1 ? '' : 's').' missing an alt attribute',
            ['missing' => $missing, 'total_images' => $doc->count('//img')],
            'img_alt',
        )];
    }
}
