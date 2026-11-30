<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class CxpCsatScheduleTest extends TestCase
{
    public function test_csat_autosend_runs_every_thirty_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'cxp:csat-send --send --only-autosend'));

        $this->assertNotNull($event);
        $this->assertSame('*/30 * * * *', $event->expression);
    }

    public function test_wa_status_check_still_runs_every_fifteen_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'cxp:csat-wa-status --limit=100'));

        $this->assertNotNull($event);
        $this->assertSame('*/15 * * * *', $event->expression);
    }
}
