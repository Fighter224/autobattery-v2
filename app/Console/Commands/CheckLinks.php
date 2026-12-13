<?php

namespace App\Console\Commands;

use App\Link\Link;
use App\Support\Systems;
use Illuminate\Console\Command;
use Throwable;

/** Tells whether every other system can be reached from this computer, and why not. */
class CheckLinks extends Command
{
    protected $signature = 'autobattery:check';

    protected $description = 'Test the link from this computer to every system';

    public function handle(): int
    {
        $failed = 0;
        $rows = [];
        foreach (Systems::ALL as $system) {
            try {
                Link::call($system, 'ping');
                $result = 'OK';
            } catch (Throwable $e) {
                $failed++;
                $result = 'FAILED: '.$e->getMessage();
            }
            $rows[] = [Systems::label($system), Systems::runsHere($system) ? 'this computer' : (config("autobattery.urls.$system") ?: 'not set'), $result];
        }
        $this->table(['System', 'Where', 'Link'], $rows);
        if (count(Systems::running()) < 5 && blank(config('autobattery.link_token'))) {
            $this->warn('LINK_TOKEN is empty. Put the same token in .env on every computer.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
