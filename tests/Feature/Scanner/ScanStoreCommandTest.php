<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use App\Scanner\Tls\CertificateFetcher;
use App\Scanner\Tls\CertificateInfo;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScanStoreCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_scans_and_reports_findings(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $store = Store::create(['name' => 'Vuln', 'primary_url' => 'https://vuln.test']);

        $this->app->bind(CertificateFetcher::class, fn () => new class implements CertificateFetcher
        {
            public function fetch(string $host, int $port = 443): CertificateInfo
            {
                return new CertificateInfo(new DateTimeImmutable('+90 days'), $host);
            }
        });

        $this->artisan('scanner:scan', ['store' => $store->id])
            ->assertExitCode(0)
            ->expectsOutputToContain('security_headers');
    }

    public function test_command_fails_for_unknown_store(): void
    {
        $this->artisan('scanner:scan', ['store' => 999])->assertExitCode(1);
    }
}
