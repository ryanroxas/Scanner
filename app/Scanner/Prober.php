<?php

declare(strict_types=1);

namespace App\Scanner;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Prober
{
    public function fetch(string $url): Response
    {
        return Http::withHeaders(['User-Agent' => (string) config('scanner.user_agent')])
            ->timeout((int) config('scanner.http_timeout', 10))
            ->withOptions(['allow_redirects' => true])
            ->get($url);
    }
}
