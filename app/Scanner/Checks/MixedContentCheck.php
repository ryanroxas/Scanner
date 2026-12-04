<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Finds subresources loaded over plain http:// on a page served over https://.
 * Browsers block active mixed content (scripts, iframes, form posts) and warn on
 * passive mixed content (images, stylesheets, media).
 */
class MixedContentCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'mixed_content';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->prober->fetch($target->url);

        // Mixed content only exists when the page itself is delivered over https.
        $effective = (string) ($response->effectiveUri() ?? $target->url);
        if (strtolower((string) parse_url($effective, PHP_URL_SCHEME)) !== 'https') {
            return [];
        }

        $html = $response->body();
        $findings = [];

        $categories = [
            ['script', Severity::High, '/<script\b[^>]*\bsrc\s*=\s*["\']?(http:\/\/[^"\'\s>]+)/i', 'script(s) loaded over http (active mixed content)'],
            ['iframe', Severity::High, '/<iframe\b[^>]*\bsrc\s*=\s*["\']?(http:\/\/[^"\'\s>]+)/i', 'iframe(s) embedded over http (active mixed content)'],
            ['form', Severity::High, '/<form\b[^>]*\baction\s*=\s*["\']?(http:\/\/[^"\'\s>]+)/i', 'form(s) submitting over http'],
            ['stylesheet', Severity::Medium, '/<link\b[^>]*\bhref\s*=\s*["\']?(http:\/\/[^"\'\s>]+)/i', 'stylesheet/link(s) loaded over http'],
            ['image', Severity::Medium, '/<img\b[^>]*\bsrc\s*=\s*["\']?(http:\/\/[^"\'\s>]+)/i', 'image(s) loaded over http'],
        ];

        foreach ($categories as [$id, $severity, $pattern, $desc]) {
            if (preg_match_all($pattern, $html, $m) && $m[1] !== []) {
                $urls = array_values(array_unique($m[1]));
                $findings[] = new FindingData(
                    $this->key(),
                    $severity,
                    count($urls).' '.$desc,
                    ['urls' => array_slice($urls, 0, 10), 'count' => count($urls)],
                    $id,
                );
            }
        }

        return $findings;
    }
}
