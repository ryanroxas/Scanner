<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use App\Scanner\Scheduling\OutboundRateLimiter;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OutboundRateLimiterTest extends TestCase
{
    public function test_permits_up_to_budget_then_reports_over_budget(): void
    {
        // maxWait 0 → deterministic, never sleeps in the test.
        $limiter = new OutboundRateLimiter(perHostPerMinute: 3, maxWaitMicroseconds: 0);
        $key = 'scanner:outbound:'.sha1('shop.test');

        $limiter->throttle('shop.test');
        $limiter->throttle('shop.test');
        $this->assertFalse(RateLimiter::tooManyAttempts($key, 3), 'still under budget after 2 hits');

        $limiter->throttle('shop.test');
        $this->assertTrue(RateLimiter::tooManyAttempts($key, 3), 'over budget after 3 hits');
    }

    public function test_separate_hosts_have_independent_budgets(): void
    {
        $limiter = new OutboundRateLimiter(perHostPerMinute: 1, maxWaitMicroseconds: 0);

        $limiter->throttle('a.test');
        $limiter->throttle('a.test');

        $this->assertTrue(RateLimiter::tooManyAttempts('scanner:outbound:'.sha1('a.test'), 1));
        $this->assertFalse(RateLimiter::tooManyAttempts('scanner:outbound:'.sha1('b.test'), 1));
    }
}
