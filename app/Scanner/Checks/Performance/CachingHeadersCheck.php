<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Performance;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class CachingHeadersCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'perf_caching';
    }

    public function run(SiteTarget $target): array
    {
        $response = $this->fetch($target);

        $cacheControl = (string) $response->header('Cache-Control');
        $hasValidator = $response->header('ETag') !== '' || $response->header('Last-Modified') !== '';
        $noStore = str_contains(strtolower($cacheControl), 'no-store');

        // Fine if the server declares freshness or provides a validator.
        if (($cacheControl !== '' && ! $noStore) || $hasValidator) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Info,
            'No caching headers (Cache-Control / ETag / Last-Modified) — repeat visits refetch everything',
            ['cache_control' => $cacheControl ?: null],
            'caching',
        )];
    }
}
