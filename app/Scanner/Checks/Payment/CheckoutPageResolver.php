<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Payment;

use App\Models\StoreScanSetting;
use App\Scanner\StoreTarget;

class CheckoutPageResolver
{
    public function resolve(StoreTarget $target): ?string
    {
        $setting = StoreScanSetting::query()->where('store_id', $target->storeId)->first();

        $path = $setting?->checkout_path ?? config('scanner.checkout_path', '/checkout');

        if ($path === '') {
            return null;
        }

        return rtrim($target->url, '/').'/'.ltrim($path, '/');
    }
}
