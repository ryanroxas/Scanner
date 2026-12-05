<?php

declare(strict_types=1);

namespace App\Scanner\Checks\BestPractice;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class HttpsRedirectCheck extends HtmlPageCheck
{
    public function appliesTo(SiteTarget $target): bool
    {
        return strtolower((string) parse_url($target->url, PHP_URL_SCHEME)) === 'https';
    }

    public function key(): string
    {
        return 'bp_https_redirect';
    }

    public function run(SiteTarget $target): array
    {
        $httpUrl = preg_replace('#^https://#i', 'http://', $target->url);
        $response = $this->prober->fetchWithoutRedirects($httpUrl);

        $location = (string) $response->header('Location');
        $redirectsToHttps = $response->redirect() && str_starts_with(strtolower($location), 'https://');

        if ($redirectsToHttps) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Medium,
            'Plain HTTP is not redirected to HTTPS',
            ['status' => $response->status(), 'location' => $location ?: null],
            'https_redirect',
        )];
    }
}
