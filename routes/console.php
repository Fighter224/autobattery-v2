<?php

use Illuminate\Support\Facades\Schedule;

// withoutOverlapping(minutes): a computer switched off in the middle of a task leaves its lock behind. The lock must run out
// soon, or the task is skipped for a whole day (Laravel's default).

// Keep the systems in step: send waiting events every minute.
Schedule::command('autobattery:sync')->everyMinute()->withoutOverlapping(5);

// A backup of each system at the times set at HQ (Settings → Backup & recovery). Checked every minute, so a backup
// starts on time and laptops that were off catch up as soon as they are on; a failed try waits ten minutes.
Schedule::command('autobattery:backup --if-due')->everyMinute()->withoutOverlapping(60);

// The bell: reminders about low stock, bills due and unpaid invoices (each at most once a day), and messages older than
// 30 days deleted. Hourly, so laptops that were off catch up.
Schedule::command('autobattery:notify-daily')->hourly()->withoutOverlapping(30);
