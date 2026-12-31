<?php

namespace App\Filament\Pages;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Schedule;
use App\Backup\Shelf;
use App\Link\LinkUnavailable;
use App\Support\Proofs;
use App\Support\Staff;
use App\Support\Systems;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

/** Settings → Backup & recovery, for admins. Backups are kept at HQ; HQ also sees every system's and can download them. */
class BackupRecovery extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 99;

    protected static ?string $navigationLabel = 'Backup & recovery';

    protected static ?string $title = 'Backup & recovery';

    protected static ?string $slug = 'backup';

    protected string $view = 'filament.pages.backup-recovery';

    /** HQ's list of every file: show one system or one day only. */
    public string $onlySystem = '';

    public string $onlyDate = '';

    public static function canAccess(): bool
    {
        $user = Staff::user();

        return $user !== null && ($user->is_admin || $user->role === 'admin');
    }

    private function system(): string
    {
        return Filament::getCurrentPanel()->getId();
    }

    /** Other systems: the schedule HQ set for them, read-only. */
    public function getSubheading(): ?string
    {
        if ($this->system() === 'hq') {
            return 'Each system backs itself up at the times set under Backup schedule. HQ keeps every backup for the days set there.';
        }
        $schedule = Schedule::of($this->system());

        return $schedule === null
            ? 'Backed up once a day while the app is running. HQ sets the backup times; they have not reached this system yet.'
            : 'Backed up '.Schedule::describe($schedule['times']).' — set by HQ. HQ keeps each backup for '.$schedule['keep_days'].' days. '
                .'Next backup: '.self::day(Schedule::nextSlot($schedule['times'])).'.';
    }

    /** HQ: when every system backs up, and how many days HQ keeps the files. */
    public function scheduleAction(): Action
    {
        $fields = function (string $prefix, ?string $own = null) {
            $shown = fn (Get $get) => $own === null || $get($own);
            $times = [];
            foreach (range(1, Schedule::MAX_TIMES) as $n) {
                $times[] = TimePicker::make("{$prefix}time_$n")->label("Backup $n at")->seconds(false)
                    ->visible(fn (Get $get) => $shown($get) && (int) $get("{$prefix}count") >= $n)
                    ->required(fn (Get $get) => $shown($get) && (int) $get("{$prefix}count") >= $n)
                    ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get, $prefix, $n) {
                        for ($m = 1; $m < $n; $m++) {
                            if (substr((string) $get("{$prefix}time_$m"), 0, 5) === substr((string) $value, 0, 5)) {
                                $fail('Each backup time must be different.');
                            }
                        }
                    }]);
            }

            return [
                Select::make("{$prefix}count")->label('Backups a day')->options(array_combine(range(1, Schedule::MAX_TIMES), range(1, Schedule::MAX_TIMES)))
                    ->default(1)->selectablePlaceholder(false)->live()->visible($shown),
                ...$times,
                TextInput::make("{$prefix}keep_days")->label('Keep backups for')->suffix('days')->integer()->minValue(1)->maxValue(Schedule::MAX_KEEP_DAYS)
                    ->default(Schedule::FALLBACK_KEEP_DAYS)->required($shown)->visible($shown),
            ];
        };

        $sections = [Section::make('Every system')->description('Times of day in '.config('app.timezone').'. A computer that was off backs up once when it is back on.')
            ->schema($fields('all_'))->columns(2)];
        foreach (Systems::ALL as $system) {
            $sections[] = Section::make(Systems::label($system))->collapsible()->schema([
                Toggle::make("own_$system")->label('Own times for '.Systems::label($system))->live()->columnSpanFull(),
                ...$fields("{$system}_", "own_$system"),
            ])->columns(2);
        }

        return Action::make('schedule')->label('Change schedule')->icon('heroicon-o-clock')->color('gray')
            ->visible(fn () => $this->system() === 'hq')
            ->modalHeading('Backup schedule')->modalSubmitActionLabel('Save schedule')->modalWidth('3xl')
            ->fillForm(fn () => self::scheduleForm())
            ->schema($sections)
            ->action(function (array $data) {
                $read = fn (string $prefix) => ['keep_days' => (int) ($data["{$prefix}keep_days"] ?? 0),
                    'times' => array_map(fn ($n) => $data["{$prefix}time_$n"] ?? '', range(1, max(1, min(Schedule::MAX_TIMES, (int) ($data["{$prefix}count"] ?? 1)))))];
                try {
                    Schedule::save($read('all_'), collect(Systems::ALL)->mapWithKeys(fn ($s) => [$s => ($data["own_$s"] ?? false) ? $read("{$s}_") : null])->all(), Staff::name());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('Not saved')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                foreach (Systems::ALL as $system) {
                    Shelf::hq()->prune($system); // fewer days to keep: old files go now
                }
                Notification::make()->title('Backup schedule saved')->body('The other systems get the new times within a minute.')->success()->send();
            });
    }

    private static function scheduleForm(): array
    {
        $state = [];
        foreach (Schedule::rows() as $system => $row) {
            $prefix = $system === Schedule::DEFAULT ? 'all_' : "{$system}_";
            $state["{$prefix}count"] = count($row['times']);
            $state["{$prefix}keep_days"] = $row['keep_days'];
            foreach ($row['times'] as $i => $time) {
                $state["{$prefix}time_".($i + 1)] = $time;
            }
            if ($system !== Schedule::DEFAULT) {
                $state["own_$system"] = ! $row['uses_default'];
            }
        }

        return $state;
    }

    private static function day(Carbon $at): string
    {
        return ($at->isToday() ? 'today' : ($at->isTomorrow() ? 'tomorrow' : $at->format('d M'))).', '.$at->format('H:i');
    }

    protected function getHeaderActions(): array
    {
        $hq = $this->system() === 'hq';

        return [
            Action::make('backUp')->label('Back up now')->icon('heroicon-o-arrow-up-tray')
                ->action(fn () => $this->attempt(fn () => Backup::make($this->system(), Staff::name()), 'Backed up to HQ',
                    'A copy was saved on this computer only.')),
            Action::make('upload')->label('Upload a backup file')->icon('heroicon-o-document-arrow-up')->color('gray')
                ->modalHeading('Restore '.Systems::label($this->system()).' from a file')
                ->modalDescription('Works without HQ. Everything in this system is replaced by the data in the file; the other systems do not change. '
                    .'The current data is saved on this computer first, so you can undo this.')
                ->modalSubmitActionLabel('Restore this file')
                ->schema([
                    FileUpload::make('file')->label('Backup file (.sqlite.gz)')->required()->storeFiles(false)->maxSize(8192)
                        ->helperText('A file from the Download button, for '.Systems::label($this->system()).'.'),
                ])
                ->action(fn (array $data) => $this->attempt(
                    fn () => Backup::picturesNote(Backup::apply($this->system(), (string) $data['file']->get(), Staff::name())), 'Backup restored', 'Nothing was changed.')),
            Action::make('backUpAll')->label('Back up all systems')->icon('heroicon-o-square-3-stack-3d')->color('gray')->visible($hq)
                ->requiresConfirmation()->modalDescription('Makes one backup of every system now, so all five can go back to the same point.')
                ->action(function () {
                    $problems = array_filter(Backup::makeAll(Staff::name()));
                    $done = count(Systems::ALL) - count($problems);
                    $note = Notification::make()->title("$done of ".count(Systems::ALL).' systems backed up');
                    $problems ? $note->body('Not backed up: '.implode(', ', array_map(Systems::label(...), array_keys($problems))).'. Check that they are on, then try again.')->warning()->persistent()
                        : $note->success();
                    $note->send();
                }),
            Action::make('downloadAll')->label('Download all')->icon('heroicon-o-arrow-down-tray')->color('gray')->visible($hq)
                ->requiresConfirmation()->modalDescription('One zip file with every backup HQ has. It contains customer details and logins: keep it somewhere safe, away from this computer.')
                ->action(fn () => $this->zip()),
        ];
    }

    /** One file, for a USB drive. Only HQ can download another system's. */
    public function downloadAction(): Action
    {
        return Action::make('download')->label('Download')->icon('heroicon-o-arrow-down-tray')->color('gray')->size('sm')
            ->action(function (array $arguments) {
                $own = $this->system();
                $system = $own === 'hq' ? (string) ($arguments['system'] ?? 'hq') : $own;
                $id = (string) ($arguments['id'] ?? '');
                $gz = null;
                $this->attempt(function () use (&$gz, $system, $id, $arguments) {
                    $gz = Backup::fetch($system, $id, (bool) ($arguments['here'] ?? false));
                }, null, 'The file was not downloaded.');

                return $gz === null ? null : response()->streamDownload(fn () => print ($gz), "autobattery-$system-$id.sqlite.gz", ['Content-Type' => 'application/gzip']);
            });
    }

    public function restoreAction(): Action
    {
        return Action::make('restore')->label('Restore')->icon('heroicon-o-arrow-uturn-left')->color('danger')->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => 'Restore '.Systems::label($this->system()).' to '.($arguments['when'] ?? 'this backup').'?')
            ->modalDescription('Everything entered in this system after that time is removed. The other systems do not change, so they may no longer match: '
                .'for example, stock already taken for a sale that is gone. Tables that were lost are made again. To keep all five in step, restore each one to the same "All systems" backup. '
                .'The current data is saved on this computer first, so you can undo this.')
            ->modalSubmitActionLabel('Restore this backup')
            ->action(fn (array $arguments) => $this->attempt(
                fn () => Backup::picturesNote(Backup::restore($this->system(), (string) ($arguments['id'] ?? ''), (bool) ($arguments['here'] ?? false), Staff::name())),
                'Backup restored', 'Nothing was changed.'));
    }

    private function attempt(callable $do, ?string $success, string $otherwise): void
    {
        try {
            $note = $do(); // may give a line for the message, e.g. pictures brought back after a restore
            if ($success !== null) {
                Notification::make()->title($success)->body(is_string($note) ? $note : null)->success()->send();
            }
        } catch (LinkUnavailable $e) {
            report($e);
            Notification::make()->title("HQ can't be reached")->body($otherwise.' Try again when HQ is back.')->danger()->persistent()->send();
        } catch (BackupFailed $e) {
            Notification::make()->title('Not done')->body($e->getMessage())->danger()->persistent()->send();
        }
    }

    private function zip()
    {
        $file = storage_path('app/private/backups-here/'.uniqid('work-', true).'.zip');
        File::ensureDirectoryExists(dirname($file));
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE);
        foreach (Systems::ALL as $system) {
            foreach (Shelf::hq()->list($system) as $info) {
                $zip->addFromString("$system/{$info['id']}.sqlite.gz", Shelf::hq()->get($system, $info['id'])['gz']);
                $zip->addFromString("$system/{$info['id']}.json", json_encode($info, JSON_PRETTY_PRINT));
            }
        }
        if ($zip->count() === 0) {
            $zip->close();
            File::delete($file);
            Notification::make()->title('There are no backups yet')->warning()->send();

            return null;
        }
        $zip->close();

        return response()->download($file, 'autobattery-backups-'.now()->format('Ymd-His').'.zip')->deleteFileAfterSend();
    }

    protected function getViewData(): array
    {
        $system = $this->system();
        $error = null;
        try {
            $backups = Backup::versions($system);
        } catch (Throwable $e) {
            report($e);
            $backups = [];
            $error = $e->getMessage();
        }

        return [
            'backups' => $backups, 'error' => $error, 'here' => Shelf::local()->list($system),
            ...($system === 'hq' ? $this->everyFile() : ['latest' => [], 'files' => [], 'totalBytes' => 0]),
        ];
    }

    /**
     * HQ: each system's schedule, last and next backup, "missed" when a backup time passed over an hour ago and no backup
     * arrived since, the space used, and every file by date and time.
     */
    private function everyFile(): array
    {
        $lists = collect(Systems::ALL)->mapWithKeys(fn ($s) => [$s => Shelf::hq()->list($s)]);

        return [
            'latest' => $lists->map(function (array $list, string $system) {
                $schedule = Schedule::atHq($system);

                return [
                    'info' => $list[0] ?? null,
                    'schedule' => $schedule,
                    'plan' => ucfirst(Schedule::describe($schedule['times'])).($schedule['own'] ? '' : ' (every system)').', kept '.$schedule['keep_days'].' days',
                    'next' => self::day(Schedule::nextSlot($schedule['times'])),
                    'missed' => $list === [] || Carbon::parse($list[0]['made_at'])->lt(Schedule::lastSlot($schedule['times'], now()->subHour())),
                    'bytes' => array_sum(array_column($list, 'size')),
                    'pictures' => isset(Proofs::TABLES[$system]) ? Proofs::countAtHq($system) : null,
                ];
            })->all(),
            'totalBytes' => $lists->flatten(1)->sum('size'),
            'files' => $lists->flatten(1)
                ->when($this->onlySystem !== '', fn ($all) => $all->where('system', $this->onlySystem))
                ->when($this->onlyDate !== '', fn ($all) => $all->filter(fn ($b) => Carbon::parse($b['made_at'])->toDateString() === $this->onlyDate))
                ->sortByDesc('id')->values()->all(),
        ];
    }
}
