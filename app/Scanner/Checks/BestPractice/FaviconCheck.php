<?php

declare(strict_types=1);

namespace App\Scanner\Checks\BestPractice;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class FaviconCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'bp_favicon';
    }

    public function run(SiteTarget $target): array
    {
        $doc = $this->document($this->fetch($target));

        if ($doc->linkRel('icon') !== null || $doc->linkRel('shortcut icon') !== null) {
            return [];
        }

        // No declared icon — the browser falls back to /favicon.ico.
        if ($this->prober->fetch($this->baseUrl($target).'/favicon.ico')->successful()) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Info,
            'No favicon (no <link rel="icon"> and no /favicon.ico)',
            ['url' => $target->url],
            'favicon',
        )];
    }
}
