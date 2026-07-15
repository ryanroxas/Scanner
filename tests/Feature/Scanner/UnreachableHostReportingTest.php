<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Store;
use App\Scanner\Contracts\Check;
use App\Scanner\Reporting\Remediation;
use App\Scanner\Reporting\ReportBuilder;
use App\Scanner\Reporting\ScanReportMail;
use App\Scanner\ScanRunner;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

/**
 * When a host is unreachable every check fails identically, and the report used to
 * pair "Check cookie_flags failed" with "Set the Secure, HttpOnly, and SameSite
 * attributes on session cookies" -- fix-it advice for a check that never ran.
 */
class UnreachableHostReportingTest extends TestCase
{
    use RefreshDatabase;

    private function unreachableCheck(string $key): Check
    {
        return new class($key) implements Check
        {
            public function __construct(private string $key) {}

            public function key(): string
            {
                return $this->key;
            }

            public function appliesTo(StoreTarget $target): bool
            {
                return true;
            }

            public function run(StoreTarget $target): array
            {
                throw new ConnectionException('cURL error 35: OpenSSL SSL routines::tlsv1 alert internal error');
            }
        };
    }

    public function test_unreachable_host_is_reported_as_such_not_as_a_generic_failure(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        (new ScanRunner([$this->unreachableCheck('cookie_flags')]))
            ->run(new StoreTarget($store->id, $store->primary_url), $scan);

        $finding = $scan->findings()->firstWhere('check_key', 'cookie_flags');

        $this->assertStringContainsString('unreachable', strtolower($finding->title));
        $this->assertSame('error', $finding->severity->value);

        // Identity isn't persisted directly -- ScanRunner hashes it into the fingerprint.
        // Pinning it here proves the finding is the host_unreachable one, so it stays
        // distinct from the generic check_error fingerprint across scans.
        $this->assertSame(
            sha1('cookie_flags|https://shop.test|host_unreachable'),
            $finding->fingerprint,
        );
    }

    public function test_error_findings_do_not_get_the_checks_fix_it_advice(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        (new ScanRunner([$this->unreachableCheck('cookie_flags')]))
            ->run(new StoreTarget($store->id, $store->primary_url), $scan);

        $finding = $scan->findings()->firstWhere('check_key', 'cookie_flags');

        // The cookie advice is for a check that never ran; it must not be offered.
        $this->assertNotSame(Remediation::for('cookie_flags'), Remediation::forFinding($finding));
        $this->assertStringContainsString('could not complete', strtolower(Remediation::forFinding($finding)));
    }

    public function test_real_findings_still_get_their_specific_remediation(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'completed']);
        $finding = $scan->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'cookie_flags',
            'severity' => 'medium',
            'title' => 'Session cookie missing Secure flag',
            'detail' => [],
            'fingerprint' => 'fp-1',
            'first_seen_at' => now(),
        ]);

        $this->assertSame(Remediation::for('cookie_flags'), Remediation::forFinding($finding));
    }

    public function test_the_email_shows_honest_remediation_for_an_unreachable_host(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test', 'owner_email' => 'o@shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        (new ScanRunner([$this->unreachableCheck('cookie_flags')]))
            ->run(new StoreTarget($store->id, $store->primary_url), $scan);

        $rendered = (new ScanReportMail((new ReportBuilder)->build($scan->fresh())))->render();

        $this->assertStringNotContainsString('Set the Secure, HttpOnly, and SameSite attributes', $rendered);
    }
}
