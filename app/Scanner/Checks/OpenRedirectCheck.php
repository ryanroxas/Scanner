<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * ACTIVE probe. Appends a crafted redirect parameter pointing at an external
 * host and checks whether the server issues a redirect to it — an open redirect,
 * usable for phishing and OAuth token theft.
 */
class OpenRedirectCheck implements Check
{
    private const PROBE_HOST = 'rx-open-redirect-probe.example';

    private const PARAMS = ['next', 'url', 'redirect', 'return', 'returnUrl', 'return_url', 'continue', 'dest', 'destination', 'redirect_uri', 'goto'];

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'open_redirect';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $base = $target->url;
        $sep = str_contains($base, '?') ? '&' : '?';
        $payload = 'https://'.self::PROBE_HOST.'/';
        $findings = [];

        foreach (self::PARAMS as $param) {
            $url = $base.$sep.$param.'='.rawurlencode($payload);
            $response = $this->prober->fetchWithoutRedirects($url);

            if ($response->status() < 300 || $response->status() >= 400) {
                continue;
            }

            $location = (string) $response->header('Location');
            if ($location === '') {
                continue;
            }

            $host = strtolower((string) parse_url($location, PHP_URL_HOST));
            if ($host === self::PROBE_HOST) {
                $findings[] = new FindingData(
                    $this->key(),
                    Severity::High,
                    "Open redirect via ?{$param} — redirects to an attacker-controlled URL",
                    ['parameter' => $param, 'location' => $location],
                    $param,
                );
            }
        }

        return $findings;
    }
}
