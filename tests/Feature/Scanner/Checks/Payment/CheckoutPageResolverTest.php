<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks\Payment;

use App\Models\Store;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\StoreTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutPageResolverTest extends TestCase
{
    use RefreshDatabase;

    private function target(Store $store): StoreTarget
    {
        return new StoreTarget($store->id, $store->primary_url);
    }

    private function store(): Store
    {
        return Store::create(['name' => 'Shop', 'primary_url' => 'https://shop.test/']);
    }

    public function test_uses_config_default_when_no_setting(): void
    {
        $store = $this->store();
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_uses_config_default_when_setting_path_is_null(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => null]);
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_uses_per_store_custom_path(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '/pay/now']);
        $this->assertSame('https://shop.test/pay/now', (new CheckoutPageResolver)->resolve($this->target($store)));
    }

    public function test_empty_path_disables(): void
    {
        $store = $this->store();
        $store->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '']);
        $this->assertNull((new CheckoutPageResolver)->resolve($this->target($store)));
    }
}
