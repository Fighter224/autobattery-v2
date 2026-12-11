<?php

namespace App\Console\Commands;

use App\Link\Sync;
use App\Support\Systems;
use Illuminate\Console\Command;

class SyncSystems extends Command
{
    protected $signature = 'autobattery:sync';

    protected $description = 'Send waiting events to the other systems and refresh the lists copied from them';

    public function handle(): int
    {
        foreach (Systems::running() as $system) {
            foreach (Sync::run($system) as $line) {
                $this->line(Systems::label($system).': '.$line);
            }
        }

        return self::SUCCESS;
    }
}
