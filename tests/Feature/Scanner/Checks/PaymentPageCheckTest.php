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

class PaymentPageCheckTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT_HTML = <<<'HTML'
    <html><head>
    <script src="https://cdn.thirdparty.com/pay.js"></script>
    <script src="https://cdn.thirdparty.com/a.js" integrity="sha384-abc"></script>
    <script src="/js/app.js"></script>
    </head></html>
    HTML;

    private function check(): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, new Prober, new PaymentPageParser);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
    }

    private function fakeCheckout(string $csp = "script-src 'self'"): void
    {
        Http::fake([
            'https://shop.test/checkout' => Http::response(self::CHECKOUT_HTML, 200, ['Content-Security-Policy' => $csp]),
        ]);
    }

    private function keys(array $findings): array
    {
        return array_map(fn ($f) => $f->checkKey, $findings);
    }

    public function test_reports_third_party_inventory_and_missing_sri(): void
    {
        $this->fakeCheckout();
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        // Two third-party scripts inventoried; the relative /js/app.js is first-party (ignored).
        $inventory = array_filter($findings, fn ($f) => $f->checkKey === 'payment_script_inventory');
        $this->assertCount(2, $inventory);

        // Only pay.js lacks integrity → one SRI finding.
        $sri = array_filter($findings, fn ($f) => $f->checkKey === 'payment_script_sri');
        $this->assertCount(1, $sri);
        $this->assertSame('payment_script_sri', array_values($sri)[0]->checkKey);
        $this->assertStringContainsString('pay.js', array_values($sri)[0]->title);
    }

    public function test_first_party_allowlist_excludes_a_host(): void
    {
        config(['scanner.first_party_hosts' => ['cdn.thirdparty.com']]);
        $this->fakeCheckout();
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_script_inventory', $this->keys($findings));
    }

    // Note: these are separate tests because a second Http::fake() in one test merges
    // with the first rather than replacing it -- the original stub would keep winning.

    public function test_unsafe_inline_csp_is_flagged(): void
    {
        $this->fakeCheckout("script-src 'self' 'unsafe-inline'");
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertContains('payment_page_csp', $this->keys($findings));
    }

    public function test_wildcard_csp_is_flagged(): void
    {
        $this->fakeCheckout('script-src *');
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertContains('payment_page_csp', $this->keys($findings));
    }

    public function test_strict_csp_is_not_flagged(): void
    {
        $this->fakeCheckout("default-src 'self'; script-src 'self'");
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertNotContains('payment_page_csp', $this->keys($findings));
    }

    public function test_csp_falls_back_to_default_src_when_script_src_absent(): void
    {
        $this->fakeCheckout("default-src 'self'");
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertNotContains('payment_page_csp', $this->keys($findings));
    }

    public function test_missing_csp_is_flagged(): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response(self::CHECKOUT_HTML, 200)]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));
        $this->assertContains('payment_page_csp', $this->keys($findings));
    }

    public function test_unreachable_checkout_emits_error_finding(): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response('nope', 404)]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertCount(1, $findings);
        $this->assertSame('payment_page', $findings[0]->checkKey);
        $this->assertSame('error', $findings[0]->severity->value);
    }

    public function test_applies_to_is_false_when_checkout_disabled(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '']);

        $this->assertFalse($this->check()->appliesTo(new StoreTarget($store->id, $store->primary_url)));
    }
}
