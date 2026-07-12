<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Scheduling\OutboundRateLimiter;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Prober
{
    public function __construct(private ?OutboundRateLimiter $limiter = null) {}

    public function fetch(string $url): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->limiter?->throttle($host);

        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')])
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => true])
            ->get($url);
    }
}
