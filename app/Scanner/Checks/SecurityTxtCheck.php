<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Checks for a published security.txt (RFC 9116), which tells researchers how to
 * report vulnerabilities. Its absence is a low-severity best-practice gap.
 */
class SecurityTxtCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'security_txt';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $origin = $this->origin($target->url);

        foreach (['/.well-known/security.txt', '/security.txt'] as $path) {
            $response = $this->prober->fetch($origin.$path);
            if ($response->ok() && trim($response->body()) !== '') {
                return []; // a security.txt is published
            }
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            'No security.txt published (RFC 9116)',
            ['looked_for' => [$origin.'/.well-known/security.txt', $origin.'/security.txt']],
            'missing',
        )];
    }

    private function origin(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME)) ?: 'https';
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $scheme.'://'.$host.($port ? ':'.$port : '');
    }
}
