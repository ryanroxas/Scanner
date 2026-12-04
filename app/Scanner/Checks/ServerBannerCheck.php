<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Flags response headers that disclose server software and version numbers,
 * which make it trivial to match a host against known-CVE software.
 */
class ServerBannerCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'server_banner';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->prober->fetch($target->url);
        $findings = [];

        // A Server header is only noteworthy when it leaks a version number.
        $server = trim((string) $response->header('Server'));
        if ($server !== '' && preg_match('/\d+\.\d+/', $server)) {
            $findings[] = new FindingData(
                $this->key(),
                Severity::Low,
                'Server header discloses software version',
                ['server' => $server],
                'server',
            );
        }

        foreach (['X-Powered-By', 'X-AspNet-Version', 'X-AspNetMvc-Version', 'X-Generator'] as $header) {
            $value = trim((string) $response->header($header));
            if ($value !== '') {
                $findings[] = new FindingData(
                    $this->key(),
                    Severity::Low,
                    "{$header} header discloses technology stack",
                    ['header' => $header, 'value' => $value],
                    strtolower($header),
                );
            }
        }

        return $findings;
    }
}
