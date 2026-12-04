<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Probes CORS by sending an arbitrary Origin and inspecting the response's
 * Access-Control-Allow-Origin / -Credentials headers. Reflecting an attacker
 * origin while allowing credentials lets any site read authenticated responses.
 */
class CorsConfigCheck implements Check
{
    private const PROBE_ORIGIN = 'https://rx-scanner-cors-probe.example';

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'cors_config';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->prober->fetch($target->url, ['Origin' => self::PROBE_ORIGIN]);

        $allowOrigin = trim((string) $response->header('Access-Control-Allow-Origin'));
        $allowCreds = strtolower(trim((string) $response->header('Access-Control-Allow-Credentials'))) === 'true';

        if ($allowOrigin === '') {
            return [];
        }

        // Reflecting our arbitrary probe origin means the server echoes any origin.
        if ($allowOrigin === self::PROBE_ORIGIN) {
            return [new FindingData(
                $this->key(),
                $allowCreds ? Severity::High : Severity::Medium,
                $allowCreds
                    ? 'CORS reflects any origin with credentials allowed'
                    : 'CORS reflects any requesting origin',
                ['allow_origin' => $allowOrigin, 'allow_credentials' => $allowCreds],
                $allowCreds ? 'reflect_credentialed' : 'reflect',
            )];
        }

        if ($allowOrigin === '*') {
            return [new FindingData(
                $this->key(),
                Severity::Medium,
                'CORS allows all origins (Access-Control-Allow-Origin: *)',
                ['allow_origin' => '*'],
                'wildcard',
            )];
        }

        return [];
    }
}
