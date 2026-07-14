<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Checks\PaymentPageCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentPageHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function check(?Prober $prober = null): PaymentPageCheck
    {
        return new PaymentPageCheck(new CheckoutPageResolver, $prober ?? new Prober, new PaymentPageParser);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
    }

    private function keys(array $findings): array
    {
        return array_map(fn ($f) => $f->checkKey, $findings);
    }

    /**
     * A Prober whose response reports having landed on $landedUrl, as it would after a
     * redirect. Http::fake cannot express this: it always builds TransferStats from the
     * requested URI, so a faked response can never report a different effective URI.
     */
    private function proberLandingOn(string $landedUrl, string $html): Prober
    {
        return new class($landedUrl, $html) extends Prober
        {
            public function __construct(private string $landedUrl, private string $html)
            {
                parent::__construct();
            }

            public function fetch(string $url): Response
            {
                $psr = new PsrResponse(200, ['Content-Security-Policy' => "script-src 'self'"], $this->html);
                $response = new Response($psr);
                $response->transferStats = new TransferStats(new PsrRequest('GET', $this->landedUrl), $psr);

                return $response;
            }
        };
    }

    public function test_scripts_on_the_redirected_host_are_first_party(): void
    {
        $store = $this->store();

        // shop.test/checkout redirects to a payment host; the page's own scripts are
        // served from there. They belong to the checkout, not to a third party.
        $check = $this->check($this->proberLandingOn(
            'https://checkout.shop.test/pay',
            '<script src="https://checkout.shop.test/js/pay.js"></script>',
        ));

        $findings = $check->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_script_inventory', $this->keys($findings));
        $this->assertNotContains('external_script_drift', $this->keys($findings));
    }

    public function test_third_party_script_on_the_redirected_page_is_still_flagged(): void
    {
        $store = $this->store();

        $check = $this->check($this->proberLandingOn(
            'https://checkout.shop.test/pay',
            '<script src="https://evil.cdn.com/skim.js"></script>',
        ));

        $findings = $check->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertContains('payment_script_inventory', $this->keys($findings));
    }

    public function test_host_comparison_is_case_insensitive(): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response(
            '<script src="https://SHOP.TEST/js/app.js"></script>',
            200,
            ['Content-Security-Policy' => "script-src 'self'"],
        )]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_script_inventory', $this->keys($findings));
    }

    public function test_first_party_allowlist_is_case_insensitive(): void
    {
        config(['scanner.first_party_hosts' => ['CDN.Example.com']]);
        Http::fake(['https://shop.test/checkout' => Http::response(
            '<script src="https://cdn.example.com/a.js"></script>',
            200,
            ['Content-Security-Policy' => "script-src 'self'"],
        )]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_script_inventory', $this->keys($findings));
    }

    public function test_connection_failure_emits_checkout_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 6: could not resolve host'));
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertCount(1, $findings);
        $this->assertSame('payment_page', $findings[0]->checkKey);
        $this->assertSame('checkout_unreachable', $findings[0]->identity);
        $this->assertSame('error', $findings[0]->severity->value);
    }

    public static function weakCspProvider(): array
    {
        return [
            'any https origin' => ['script-src https:'],
            'any http origin' => ['script-src http:'],
            'wildcard host' => ['script-src https://*'],
            'bare wildcard' => ['script-src *'],
            'unsafe-inline' => ["script-src 'self' 'unsafe-inline'"],
            'unsafe-eval' => ["script-src 'self' 'unsafe-eval'"],
            'data uri' => ["script-src 'self' data:"],
            'missing header' => [null],
        ];
    }

    #[DataProvider('weakCspProvider')]
    public function test_permissive_csp_is_flagged(?string $csp): void
    {
        $headers = $csp === null ? [] : ['Content-Security-Policy' => $csp];
        Http::fake(['https://shop.test/checkout' => Http::response('<html></html>', 200, $headers)]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertContains('payment_page_csp', $this->keys($findings), "expected weak: {$csp}");
    }

    public static function strongCspProvider(): array
    {
        return [
            'self only' => ["script-src 'self'"],
            'self via default-src' => ["default-src 'self'"],
            'explicit host allowlist' => ["script-src 'self' https://js.stripe.com"],
            'nonce' => ["script-src 'self' 'nonce-abc123'"],
            'hash' => ["script-src 'self' 'sha256-abc123'"],
        ];
    }

    #[DataProvider('strongCspProvider')]
    public function test_strict_csp_is_not_flagged(string $csp): void
    {
        Http::fake(['https://shop.test/checkout' => Http::response('<html></html>', 200, ['Content-Security-Policy' => $csp])]);
        $store = $this->store();

        $findings = $this->check()->run(new StoreTarget($store->id, $store->primary_url));

        $this->assertNotContains('payment_page_csp', $this->keys($findings), "expected strong: {$csp}");
    }
}
