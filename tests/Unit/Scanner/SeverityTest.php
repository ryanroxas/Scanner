<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner;

use App\Scanner\Severity;
use PHPUnit\Framework\TestCase;

class SeverityTest extends TestCase
{
    public function test_ranks_order_from_critical_high_to_error_low(): void
    {
        $this->assertGreaterThan(Severity::High->rank(), Severity::Critical->rank());
        $this->assertGreaterThan(Severity::Info->rank(), Severity::Low->rank());
        $this->assertSame(0, Severity::Error->rank());
    }

    public function test_backed_value_is_lowercase_string(): void
    {
        $this->assertSame('critical', Severity::Critical->value);
    }
}
