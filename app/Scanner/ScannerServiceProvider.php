<?php

declare(strict_types=1);

namespace App\Scanner;

use App\Scanner\Checks\CookieFlagsCheck;
use App\Scanner\Checks\ExposedPathsCheck;
use App\Scanner\Checks\SecurityHeadersCheck;
use App\Scanner\Checks\TlsConfigCheck;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\SocketCertificateFetcher;
use Illuminate\Support\ServiceProvider;

class ScannerServiceProvider extends ServiceProvider
{
    /** Every Check implementation registered with the scanner. */
    private const CHECKS = [
        TlsConfigCheck::class,
        SecurityHeadersCheck::class,
        CookieFlagsCheck::class,
        ExposedPathsCheck::class,
    ];

    public function register(): void
    {
        $this->app->bind(CertificateFetcher::class, SocketCertificateFetcher::class);

        $this->app->tag(self::CHECKS, 'scanner.checks');

        $this->app->bind(ScanRunner::class, function ($app) {
            return new ScanRunner($app->tagged('scanner.checks'));
        });
    }
}
