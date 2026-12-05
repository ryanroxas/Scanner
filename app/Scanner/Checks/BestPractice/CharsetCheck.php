<?php

declare(strict_types=1);

namespace App\Scanner\Checks\BestPractice;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class CharsetCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'bp_charset';
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->fetch($target);
        $body = (string) $response->body();

        $inHtml = preg_match('/<meta[^>]+charset/i', $body) === 1;
        $inHeader = str_contains(strtolower((string) $response->header('Content-Type')), 'charset=');

        if ($inHtml || $inHeader) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Info,
            'No character encoding declared (meta charset or Content-Type) — risks garbled text',
            ['url' => $target->url],
            'charset',
        )];
    }
}
