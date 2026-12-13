<?php

use Illuminate\Support\Facades\Schedule;

// Keep the systems in step: send waiting events and refresh the shared lists every minute.
Schedule::command('autobattery:sync')->everyMinute()->withoutOverlapping();

// A backup of each system at HQ once a day. Checked often, because laptops are not on all the time.
Schedule::command('autobattery:backup --if-due')->everyTenMinutes()->withoutOverlapping();
