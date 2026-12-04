<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * Requests a short list of common directories and flags any that return an
 * auto-generated index page, which exposes the file tree to anyone.
 */
class DirectoryListingCheck implements Check
{
    private const DIRS = ['/images/', '/img/', '/assets/', '/uploads/', '/files/', '/backup/', '/static/'];

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'directory_listing';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $origin = $this->origin($target->url);
        $findings = [];

        foreach (self::DIRS as $dir) {
            $response = $this->prober->fetch($origin.$dir);
            if (! $response->ok()) {
                continue;
            }

            $body = $response->body();
            if (preg_match('/<title>\s*Index of \//i', $body) || preg_match('/\bDirectory listing for\b/i', $body)) {
                $findings[] = new FindingData(
                    $this->key(),
                    Severity::Medium,
                    "Directory listing enabled at {$dir}",
                    ['url' => $origin.$dir],
                    'listing:'.$dir,
                );
            }
        }

        return $findings;
    }

    private function origin(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME)) ?: 'https';
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $scheme.'://'.$host.($port ? ':'.$port : '');
    }
}
