<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-host outbound throttle. Smooths bursts with bounded backpressure; it never
 * drops a request (dropping a probe could produce a false "clean"). Global budget
 * and aggressive tuning are an ops concern, deferred per the Phase 6 design.
 */
class OutboundRateLimiter
{
    public function __construct(
        private int $perHostPerMinute,
        private int $maxWaitMicroseconds,
    ) {}

    public function throttle(string $host): void
    {
        $key = 'scanner:outbound:'.sha1($host);

        if (RateLimiter::tooManyAttempts($key, $this->perHostPerMinute)) {
            $waitMicroseconds = min(RateLimiter::availableIn($key) * 1_000_000, $this->maxWaitMicroseconds);
            if ($waitMicroseconds > 0) {
                usleep($waitMicroseconds);
            }
        }

        RateLimiter::hit($key, 60);
    }
}
