<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Accessibility;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class HtmlLangCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'a11y_html_lang';
    }

    public function run(SiteTarget $target): array
    {
        if ($this->document($this->fetch($target))->htmlLang() !== null) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Medium,
            'Page has no lang attribute on <html> (screen readers cannot determine the language)',
            ['url' => $target->url],
            'html_lang',
        )];
    }
}
