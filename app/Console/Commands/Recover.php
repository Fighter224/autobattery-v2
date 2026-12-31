<?php

namespace App\Console\Commands;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Rebuild;
use App\Backup\Shelf;
use App\Support\Systems;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Throwable;

/** Brings a system back when its tables or its whole database are gone, so its pages (and the Restore button) cannot open. */
class Recover extends Command
{
    protected $signature = 'autobattery:recover
        {system? : hq, procurement, inventory, sales or accounting; all systems on this computer when left out}
        {--file= : Use this downloaded backup file instead of the newest backup}
        {--force : Also when nothing is missing: replaces the data with the backup}';

    protected $description = 'Make lost tables or a lost database again and put the newest backup back';

    public function handle(): int
    {
        $systems = Systems::running();
        if ($one = $this->argument('system')) {
            if (! in_array($one, $systems, true)) {
                $this->components->error("$one does not run on this computer. Here: ".implode(', ', $systems).'.');

                return self::FAILURE;
            }
            $systems = [$one];
        }
        if ($this->option('file') && count($systems) !== 1) {
            $this->components->error('Say which system the file is for, for example: php artisan autobattery:recover sales --file=backup.sqlite.gz');

            return self::FAILURE;
        }
        // HQ first: the others get their backups from it.
        $failed = false;
        foreach (collect($systems)->sortBy(fn ($s) => $s === 'hq' ? 0 : 1) as $system) {
            $this->components->info(Systems::label($system));
            try {
                $this->recover($system);
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->components->error($e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function recover(string $system): void
    {
        $opens = Rebuild::opens($system);
        if ($opens && ! Rebuild::needed($system) && ! $this->option('force') && ($helpers = Rebuild::missingHelpers($system)) !== []) {
            // No records were in them, so nothing has to go back to an older backup.
            $this->line('  Missing tables: '.implode(', ', $helpers).'. All records are still there.');
            Backup::apply($system, Backup::whole($system), 'Recovery');
            $this->components->success(Systems::label($system).' is complete again. No data was lost.');

            return;
        }
        if ($opens && ! Rebuild::needed($system) && ! $this->option('force')) {
            $this->line('  Nothing is missing. Nothing was changed.');

            return;
        }
        $this->line('  '.match (true) {
            ! $opens => 'The database cannot be opened.',
            Rebuild::missing($system) !== [] => 'Missing tables: '.implode(', ', Rebuild::missing($system)).'.',
            default => 'The data will be replaced.',
        });

        // The backup is found and checked before anything is made or removed.
        [$gz, $from] = $this->backup($system);
        $this->line("  Backup: $from.");
        if ($this->input->isInteractive() && ! $this->confirm('Everything entered in '.Systems::label($system).' after that is lost. Continue?')) {
            $this->line('  Nothing was changed.');

            return;
        }
        if (! $opens) {
            Rebuild::createDatabase($system);
            $this->line('  Database made.');
        }
        $pictures = Backup::apply($system, $gz, 'Recovery', rebuild: true);
        $this->components->success(Systems::label($system).' is back: '.count(Rebuild::TABLES[$system]).' tables, with their triggers and data.');
        if ($note = Backup::picturesNote($pictures)) {
            $this->line("  $note");
        }
    }

    /** The newest backup that can be used, at HQ or on this computer. @return array{string, string} the file and where it is from */
    private function backup(string $system): array
    {
        if ($path = $this->option('file')) {
            if (! File::isFile($path)) {
                throw new BackupFailed("There is no file $path.");
            }
            $gz = File::get($path);
            Backup::inspect($system, $gz);

            return [$gz, $path];
        }

        $found = array_map(fn ($b) => $b + ['here' => true], Shelf::local()->list($system));
        try {
            $found = [...array_map(fn ($b) => $b + ['here' => false], Backup::versions($system)), ...$found];
        } catch (Throwable) {
            $this->warn("  HQ can't be reached, so only the backups on this computer are used.");
        }
        // Copies made before a restore or an update were set aside on purpose.
        $found = array_filter($found, fn ($b) => ! str_starts_with((string) $b['kind'], 'before '));
        usort($found, fn ($a, $b) => Carbon::parse($b['made_at']) <=> Carbon::parse($a['made_at']));
        $why = null;
        foreach ($found as $b) {
            $when = Carbon::parse($b['made_at'])->setTimezone(config('app.timezone'))->format('j M Y, H:i');
            try {
                $gz = Backup::fetch($system, $b['id'], $b['here']);
                Backup::inspect($system, $gz);

                return [$gz, "$when, from ".($b['here'] ? 'this computer' : 'HQ')];
            } catch (Throwable $e) {
                $why ??= $e->getMessage();
                $this->warn("  Skipped the backup of $when: {$e->getMessage()}");
            }
        }

        throw new BackupFailed($why === null
            ? 'There is no backup of this system. Nothing was changed. To start empty: php artisan autobattery:install'
            : 'None of the backups can be used. Nothing was changed.');
    }
}
