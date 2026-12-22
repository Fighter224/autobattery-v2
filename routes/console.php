<?php

use Illuminate\Support\Facades\Schedule;

// Keep the systems in step: send waiting events and refresh the shared lists every minute.
Schedule::command('autobattery:sync')->everyMinute()->withoutOverlapping();

// A backup of each system at the times set at HQ (Settings → Backup & recovery). Checked every minute, so a backup
// starts on time and laptops that were off catch up as soon as they are on; a failed try waits ten minutes.
Schedule::command('autobattery:backup --if-due')->everyMinute()->withoutOverlapping();

// The bell: reminders about low stock, bills due and unpaid invoices (each at most once a day), and messages older than
// 30 days deleted. Hourly, so laptops that were off catch up.
Schedule::command('autobattery:notify-daily')->hourly()->withoutOverlapping();
