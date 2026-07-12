<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Scheduling;

use App\Scanner\Scheduling\Frequency;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class FrequencyTest extends TestCase
{
    public function test_next_advances_by_one_period(): void
    {
        $from = Carbon::parse('2026-07-12 09:00:00');

        $this->assertEquals('2026-07-13 09:00:00', Frequency::Daily->next($from)->toDateTimeString());
        $this->assertEquals('2026-07-19 09:00:00', Frequency::Weekly->next($from)->toDateTimeString());
        $this->assertEquals('2026-08-12 09:00:00', Frequency::Monthly->next($from)->toDateTimeString());
    }

    public function test_next_does_not_mutate_the_input(): void
    {
        $from = Carbon::parse('2026-07-12 09:00:00');
        Frequency::Daily->next($from);
        $this->assertEquals('2026-07-12 09:00:00', $from->toDateTimeString());
    }

    public function test_from_string_maps_known_and_defaults_unknown_to_weekly(): void
    {
        $this->assertSame(Frequency::Daily, Frequency::fromString('daily'));
        $this->assertSame(Frequency::Monthly, Frequency::fromString('monthly'));
        $this->assertSame(Frequency::Weekly, Frequency::fromString(null));
        $this->assertSame(Frequency::Weekly, Frequency::fromString('fortnightly'));
    }
}
