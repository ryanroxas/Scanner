<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Flags cross-origin <script> and stylesheet <link> tags that have no integrity
 * attribute. Without SRI, a compromised CDN can serve tampered code that the
 * browser will execute.
 */
class SubresourceIntegrityCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'subresource_integrity';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->prober->fetch($target->url);
        $html = $response->body();
        $pageHost = strtolower((string) parse_url((string) ($response->effectiveUri() ?? $target->url), PHP_URL_HOST));

        $findings = [];

        $specs = [
            ['script', '/<script\b[^>]*\bsrc\s*=\s*["\']?(https?:\/\/[^"\'\s>]+)[^>]*>/i', 'cross-origin script(s) without Subresource Integrity'],
            ['style', '/<link\b[^>]*\bhref\s*=\s*["\']?(https?:\/\/[^"\'\s>]+)[^>]*>/i', 'cross-origin stylesheet(s) without Subresource Integrity'],
        ];

        foreach ($specs as [$id, $pattern, $desc]) {
            preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
            $offenders = [];

            foreach ($matches as $match) {
                $tag = $match[0];
                $url = $match[1];

                // Stylesheets: only rel=stylesheet links carry executable risk worth SRI.
                if ($id === 'style' && ! preg_match('/\brel\s*=\s*["\']?stylesheet/i', $tag)) {
                    continue;
                }

                $resourceHost = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($resourceHost === '' || $resourceHost === $pageHost) {
                    continue; // same-origin resources don't need SRI
                }

                if (! preg_match('/\bintegrity\s*=/i', $tag)) {
                    $offenders[] = $url;
                }
            }

            $offenders = array_values(array_unique($offenders));
            if ($offenders !== []) {
                $findings[] = new FindingData(
                    $this->key(),
                    Severity::Medium,
                    count($offenders).' '.$desc,
                    ['urls' => array_slice($offenders, 0, 10), 'count' => count($offenders)],
                    $id,
                );
            }
        }

        return $findings;
    }
}
