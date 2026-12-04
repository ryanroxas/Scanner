<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

use App\Models\SiteScanSetting;
use App\Scanner\SiteTarget;

class CheckoutPageResolver
{
    public function resolve(SiteTarget $target): ?string
    {
        $setting = SiteScanSetting::query()->where('site_id', $target->siteId)->first();

        $path = $setting?->checkout_path ?? config('scanner.checkout_path', '/checkout');

        if ($path === '') {
            return null;
        }

        return rtrim($target->url, '/').'/'.ltrim($path, '/');
    }
}
