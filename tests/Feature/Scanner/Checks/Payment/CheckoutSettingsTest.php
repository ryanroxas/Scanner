<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Checks\Payment;

use App\Models\Site;
use App\Models\SiteScanSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_path_is_fillable_and_persists(): void
    {
        $site = Site::create(['name' => 'Shop', 'primary_url' => 'https://shop.test']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'checkout_path' => '/pay']);

        $this->assertSame('/pay', SiteScanSetting::first()->checkout_path);
    }

    public function test_config_defaults(): void
    {
        $this->assertSame('/checkout', config('scanner.checkout_path'));
        $this->assertSame([], config('scanner.first_party_hosts'));
    }
}
