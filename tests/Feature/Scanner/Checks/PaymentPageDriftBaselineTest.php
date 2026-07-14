<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Drift is only meaningful against a scan that actually inventoried the checkout page.
 * A scan that predates this check (or whose checkout was unreachable) has no inventory,
 * and treating that absence as "there were zero third-party scripts" would report every
 * long-standing script as newly appeared.
 */
class PaymentPageDriftBaselineTest extends TestCase
{
    use RefreshDatabase;

    private function check(): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
    }

    private function fakeCheckout(string $html): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response($html, 200, ['Content-Security-Policy' => "script-src 'self'"])]);
    }

    private function driftKeys(array $findings): array
    {
        return array_values(array_map(
            fn ($f) => $f->detail['src'],
            array_filter($findings, fn ($f) => $f->checkKey === 'external_script_drift'),
        ));
    }

    public function test_scan_predating_this_check_is_not_a_baseline(): void
    {
        $store = $this->store();

        // A completed scan from before PaymentPageCheck existed: it has findings from
        // other checks, but nothing ever inventoried the checkout page.
        $old = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()->subWeek()]);
        $old->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'security_headers',
            'severity' => 'high',
            'title' => 'Missing CSP header',
            'detail' => [],
            'fingerprint' => 'fp-old',
            'first_seen_at' => now(),
        ]);

        $this->fakeCheckout(
            '<script src="https://js.stripe.com/v3/"></script>'
            .'<script src="https://www.googletagmanager.com/gtag/js"></script>'
        );

        // These scripts have been on the page for years. The first scan after deploy
        // must not call them "new".
        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_scan_whose_checkout_was_unreachable_is_not_a_baseline(): void
    {
        $store = $this->store();

        $old = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()->subWeek()]);
        $old->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_page',
            'severity' => 'error',
            'title' => 'Checkout page unreachable at https://shop.test/checkout',
            'detail' => ['url' => 'https://shop.test/checkout', 'status' => 503],
            'fingerprint' => 'fp-unreachable',
            'first_seen_at' => now(),
        ]);

        $this->fakeCheckout('<script src="https://js.stripe.com/v3/"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_a_scan_that_inventoried_a_clean_page_is_still_a_baseline(): void
    {
        $store = $this->store();

        // This scan ran the check and found a CSP problem but zero third-party scripts.
        // That is a real, empty inventory -- a script appearing now IS drift.
        $old = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()->subWeek()]);
        $old->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_page_csp',
            'severity' => 'high',
            'title' => 'Checkout page has a missing or permissive Content-Security-Policy',
            'detail' => ['csp' => ''],
            'fingerprint' => 'fp-csp',
            'first_seen_at' => now(),
        ]);

        $this->fakeCheckout('<script src="https://evil.cdn.com/skim.js"></script>');

        $this->assertSame(
            ['https://evil.cdn.com/skim.js'],
            $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))),
        );
    }

    public function test_completed_with_errors_scan_is_a_valid_baseline(): void
    {
        $store = $this->store();

        $old = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed_with_errors', 'finished_at' => now()->subWeek()]);
        $old->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_script_inventory',
            'severity' => 'info',
            'title' => 'Third-party script on checkout: https://cdn.thirdparty.com/old.js',
            'detail' => ['src' => 'https://cdn.thirdparty.com/old.js', 'integrity' => 'sha384-old'],
            'fingerprint' => 'fp-inv',
            'first_seen_at' => now(),
        ]);

        $this->fakeCheckout('<script src="https://evil.cdn.com/skim.js"></script>');

        $this->assertSame(
            ['https://evil.cdn.com/skim.js'],
            $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))),
        );
    }

    public function test_failed_scan_is_skipped_in_favour_of_the_last_inventoried_scan(): void
    {
        $store = $this->store();

        $good = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()->subWeek()]);
        $good->findings()->create([
            'store_id' => $store->id,
            'check_key' => 'payment_script_inventory',
            'severity' => 'info',
            'title' => 'Third-party script on checkout: https://cdn.thirdparty.com/old.js',
            'detail' => ['src' => 'https://cdn.thirdparty.com/old.js', 'integrity' => null],
            'fingerprint' => 'fp-good',
            'first_seen_at' => now(),
        ]);

        // A newer failed scan must not shadow the good baseline.
        $store->scans()->create(['trigger' => 'scheduled', 'status' => 'failed', 'finished_at' => now()]);

        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/old.js"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }
}
