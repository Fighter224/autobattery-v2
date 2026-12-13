<?php

namespace App\Console\Commands;

use App\Backup\Backup;
use App\Support\Systems;
use Illuminate\Console\Command;
use Throwable;

/** Backs up the systems on this computer to HQ. The schedule runs it every ten minutes with --if-due: once a day for each system. */
class BackUpSystems extends Command
{
    protected $signature = 'autobattery:backup {--if-due : Only systems whose last backup at HQ is a day old}';

    protected $description = 'Back up the systems on this computer to HQ';

    public function handle(): int
    {
        $failed = false;
        foreach (Systems::running() as $system) {
            if ($this->option('if-due') && ! Backup::due($system)) {
                continue;
            }
            try {
                Backup::make($system, 'automatic', 'automatic');
                $this->line(Systems::label($system).': backed up');
            } catch (Throwable $e) {
                $failed = true;
                $this->error(Systems::label($system).': not backed up to HQ. '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
