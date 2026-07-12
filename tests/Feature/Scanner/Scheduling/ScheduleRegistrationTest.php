<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleRegistrationTest extends TestCase
{
    public function test_dispatch_and_advisory_sync_are_scheduled(): void
    {
        // Running schedule:list forces the console kernel to load routes/console.php,
        // which populates the shared Schedule singleton we then inspect.
        $this->artisan('schedule:list')->assertSuccessful();

        $events = collect(app(Schedule::class)->events());

        $dispatch = $events->first(
            fn ($e) => str_contains((string) $e->getSummaryForDisplay(), 'DispatchDueScansJob'),
        );
        $this->assertNotNull($dispatch, 'DispatchDueScansJob should be scheduled');
        $this->assertSame('* * * * *', $dispatch->expression);

        $sync = $events->first(
            fn ($e) => str_contains((string) $e->command, 'scanner:advisory-sync'),
        );
        $this->assertNotNull($sync, 'scanner:advisory-sync should be scheduled');
        $this->assertSame('0 0 * * *', $sync->expression);
    }
}
