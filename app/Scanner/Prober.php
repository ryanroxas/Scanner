<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Scheduling\OutboundRateLimiter;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Prober
{
    public function __construct(private ?OutboundRateLimiter $limiter = null) {}

    /**
     * @param  array<string,string>  $headers  extra request headers to send
     */
    public function fetch(string $url, array $headers = []): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->limiter?->throttle($host);

        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')] + $headers)
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => true])
            ->get($url);
    }

    /**
     * Fetch without following redirects, so the caller can inspect the Location
     * header itself (used by the open-redirect probe).
     *
     * @param  array<string,string>  $headers
     */
    public function fetchWithoutRedirects(string $url, array $headers = []): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->limiter?->throttle($host);

        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')] + $headers)
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => false])
            ->get($url);
    }
}
