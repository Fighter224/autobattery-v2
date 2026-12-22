<?php

namespace App\Console\Commands;

use App\Support\Alerts;
use App\Support\Notices;
use App\Support\Systems;
use Illuminate\Console\Command;
use Throwable;

/**
 * The bell's checks of each system's own data (low stock, bills due, unpaid invoices) and the clean-up of messages
 * older than 30 days. Run every hour; each message is sent at most once a day, so a laptop that was off catches up.
 */
class NotifyDaily extends Command
{
    protected $signature = 'autobattery:notify-daily';

    protected $description = 'Send the daily reminders to the bell and delete old messages';

    public function handle(): int
    {
        foreach (array_intersect(Systems::running(), Notices::SYSTEMS) as $system) {
            try {
                $made = Alerts::daily($system);
                $deleted = Notices::cleanUp($system);
                $this->line(Systems::label($system).": $made reminder(s) due today, $deleted old message(s) deleted");
            } catch (Throwable $e) {
                report($e);
                $this->error(Systems::label($system).': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
