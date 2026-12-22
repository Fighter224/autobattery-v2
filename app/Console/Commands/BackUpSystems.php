<?php

namespace App\Console\Commands;

use App\Backup\Backup;
use App\Support\Systems;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Backs up the systems on this computer to HQ. The schedule runs it every minute with --if-due: at the backup times set
 * at HQ. When HQ can't be reached, the next try waits ten minutes, so the computer is not slowed down every minute.
 */
class BackUpSystems extends Command
{
    protected $signature = 'autobattery:backup {--if-due : Only systems whose backup time has passed since their last backup reached HQ}';

    protected $description = 'Back up the systems on this computer to HQ';

    private const RETRY_MINUTES = 10;

    public function handle(): int
    {
        $failed = false;
        foreach (Systems::running() as $system) {
            if ($this->option('if-due') && (! Backup::due($system) || $this->triedLately($system))) {
                continue;
            }
            try {
                Backup::make($system, 'automatic', 'automatic');
                File::delete($this->failedMarker($system));
                $this->line(Systems::label($system).': backed up');
            } catch (Throwable $e) {
                $failed = true;
                File::put($this->failedMarker($system), now()->toIso8601String());
                $this->error(Systems::label($system).': not backed up to HQ. '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function triedLately(string $system): bool
    {
        $file = $this->failedMarker($system);

        return File::exists($file) && Carbon::parse(trim(File::get($file)))->gt(now()->subMinutes(self::RETRY_MINUTES));
    }

    private function failedMarker(string $system): string
    {
        File::ensureDirectoryExists(storage_path('app/private/backups-here'));

        return storage_path("app/private/backups-here/$system-last-failed.txt");
    }
}
