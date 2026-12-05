<?php

declare(strict_types=1);

namespace App\Scanner\Checks\BestPractice;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class DoctypeCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'bp_doctype';
    }

    public function run(SiteTarget $target): array
    {
        $body = ltrim((string) $this->fetch($target)->body());

        // Standards mode needs <!DOCTYPE html> at the top; anything else
        // (or nothing) triggers quirks mode in browsers.
        if (preg_match('/^<!doctype\s+html/i', $body) === 1) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Info,
            'Missing <!DOCTYPE html> — the browser renders in quirks mode',
            ['url' => $target->url],
            'doctype',
        )];
    }
}
