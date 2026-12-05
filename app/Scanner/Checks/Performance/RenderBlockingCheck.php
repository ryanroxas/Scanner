<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Performance;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class RenderBlockingCheck extends HtmlPageCheck
{
    private const WARN = 5;

    public function key(): string
    {
        return 'perf_render_blocking';
    }

    public function run(SiteTarget $target): array
    {
        $doc = $this->document($this->fetch($target));
        // Stylesheets always block; head scripts without async/defer block too.
        $css = $doc->count("//head//link[@rel='stylesheet']");
        $js = $doc->count('//head//script[@src][not(@async)][not(@defer)]');
        $total = $css + $js;

        if ($total < self::WARN) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            "{$total} render-blocking resources in <head> ({$css} stylesheets, {$js} scripts)",
            ['stylesheets' => $css, 'scripts' => $js],
            'render_blocking',
        )];
    }
}
