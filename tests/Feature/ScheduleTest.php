<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    /** A computer switched off in the middle of a sync must not stop syncing for a day. */
    public function test_a_lock_left_behind_runs_out_soon(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'autobattery:'));
        $this->assertCount(3, $events);
        $events->each(fn ($e) => $this->assertLessThanOrEqual(60, $e->expiresAt, $e->command));

        $sync = $events->first(fn ($e) => str_contains($e->command, 'autobattery:sync'));
        $this->assertTrue($sync->mutex->create($sync)); // started, then the computer is switched off
        $this->assertTrue($sync->shouldSkipDueToOverlapping());
        $this->travel(6)->minutes();
        $this->assertFalse($sync->shouldSkipDueToOverlapping());
        $sync->mutex->forget($sync);
    }
}
