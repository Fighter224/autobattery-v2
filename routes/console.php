<?php

use Illuminate\Support\Facades\Schedule;

// Keep the systems in step: send waiting events and refresh the shared lists every minute.
Schedule::command('autobattery:sync')->everyMinute()->withoutOverlapping();
