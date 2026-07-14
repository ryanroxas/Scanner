<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\Reporting\Remediation;
use App\Scanner\ScanRunner;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentPageEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_remediation_covers_the_new_keys(): void
    {
        foreach (['payment_script_inventory', 'payment_script_sri', 'payment_page_csp', 'external_script_drift'] as $key) {
            $this->assertNotSame(
                Remediation::for('__unmapped__'),
                Remediation::for($key),
                "expected specific remediation for {$key}",
            );
        }
    }

    public function test_payment_findings_persist_through_scanrunner(): void
    {
        Http::fake([
            'https://shop.test/checkout' => Http::response(
                '<script src="https://cdn.thirdparty.com/pay.js"></script>',
                200,
                ['Content-Security-Policy' => "script-src 'unsafe-inline'"],
            ),
        ]);

        $store = Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $scan = $store->scans()->create(['trigger' => 'on_demand', 'status' => 'queued']);

        $check = new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
        (new ScanRunner([$check]))->run(new StoreTarget($store->id, $store->primary_url), $scan);

        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_script_inventory']);
        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_script_sri', 'severity' => 'medium']);
        $this->assertDatabaseHas('findings', ['scan_id' => $scan->id, 'check_key' => 'payment_page_csp', 'severity' => 'high']);
    }
}
