<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Support;

use App\Scanner\Contracts\Check;
use App\Scanner\Html\HtmlDocument;
use App\Scanner\Prober;
use App\Scanner\SiteTarget;
use Illuminate\Http\Client\Response;

/**
 * Shared plumbing for passive checks that inspect the target's homepage HTML
 * and/or response headers (accessibility, performance, best-practices).
 */
abstract class HtmlPageCheck implements Check
{
    public function __construct(protected Prober $prober) {}

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    protected function fetch(SiteTarget $target): Response
    {
        return $this->prober->fetch($target->url);
    }

    protected function document(Response $response): HtmlDocument
    {
        return new HtmlDocument((string) $response->body());
    }

    protected function baseUrl(SiteTarget $target): string
    {
        $parts = parse_url($target->url);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }
}
