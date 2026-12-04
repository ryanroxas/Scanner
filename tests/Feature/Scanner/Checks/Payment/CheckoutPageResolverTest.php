<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks\Payment;

use App\Models\Site;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\SiteTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutPageResolverTest extends TestCase
{
    use RefreshDatabase;

    private function target(Site $site): SiteTarget
    {
        return new SiteTarget($site->id, $site->primary_url);
    }

    private function site(): Site
    {
        return Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test/']);
    }

    public function test_uses_config_default_when_no_setting(): void
    {
        $site = $this->site();
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($site)));
    }

    public function test_uses_config_default_when_setting_path_is_null(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => null]);
        $this->assertSame('https://shop.test/checkout', (new CheckoutPageResolver)->resolve($this->target($site)));
    }

    public function test_uses_per_store_custom_path(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '/pay/now']);
        $this->assertSame('https://shop.test/pay/now', (new CheckoutPageResolver)->resolve($this->target($site)));
    }

    public function test_empty_path_disables(): void
    {
        $site = $this->site();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '']);
        $this->assertNull((new CheckoutPageResolver)->resolve($this->target($site)));
    }
}
