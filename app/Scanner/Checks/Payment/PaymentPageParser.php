<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

use DOMDocument;

class PaymentPageParser
{
    /**
     * @return ScriptTag[]
     */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $scripts = [];

        foreach ($dom->getElementsByTagName('script') as $node) {
            $src = trim($node->getAttribute('src'));
            if ($src === '') {
                continue;
            }

            $integrity = trim($node->getAttribute('integrity'));
            $scripts[] = new ScriptTag($src, $integrity === '' ? null : $integrity);
        }

        return $scripts;
    }
}
