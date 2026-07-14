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

class PaymentPageDriftTest extends TestCase
{
    use RefreshDatabase;

    private function check(): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
    }

    private function fakeCheckout(string $html): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response($html, 200, ['Content-Security-Policy' => "script-src 'self'"])]);
    }

    private function seedPreviousInventory(Store $store, array $srcs): void
    {
        $scan = $store->scans()->create(['trigger' => 'scheduled', 'status' => 'completed', 'finished_at' => now()]);
        foreach ($srcs as $src => $integrity) {
            $scan->findings()->create([
                'store_id' => $store->id,
                'check_key' => 'payment_script_inventory',
                'severity' => 'info',
                'title' => "Third-party script on checkout: {$src}",
                'detail' => ['src' => $src, 'integrity' => $integrity],
                'fingerprint' => sha1("payment_script_inventory|x|{$src}"),
                'first_seen_at' => now(),
            ]);
        }
    }

    private function driftKeys(array $findings): array
    {
        return array_values(array_map(
            fn ($f) => $f->detail['src'],
            array_filter($findings, fn ($f) => $f->checkKey === 'external_script_drift'),
        ));
    }

    public function test_new_third_party_script_is_flagged_as_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/old.js' => 'sha384-old']);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/old.js" integrity="sha384-old"></script><script src="https://evil.cdn.com/skim.js"></script>');

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertSame(['https://evil.cdn.com/skim.js'], $this->driftKeys($findings));
    }

    public function test_unchanged_set_has_no_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/old.js' => null]);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/old.js"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_no_previous_scan_means_no_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->fakeCheckout('<script src="https://evil.cdn.com/skim.js"></script>');

        $this->assertSame([], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }

    public function test_changed_integrity_is_drift(): void
    {
        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $this->seedPreviousInventory($store, ['https://cdn.thirdparty.com/a.js' => 'sha384-old']);
        $this->fakeCheckout('<script src="https://cdn.thirdparty.com/a.js" integrity="sha384-NEW"></script>');

        $this->assertSame(['https://cdn.thirdparty.com/a.js'], $this->driftKeys($this->check()->run(new StoreTarget($store->id, $store->primary_url))));
    }
}
