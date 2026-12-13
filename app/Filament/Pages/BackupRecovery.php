<?php

namespace App\Filament\Pages;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Shelf;
use App\Link\LinkUnavailable;
use App\Support\Staff;
use App\Support\Systems;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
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

    protected ?string $subheading = 'HQ keeps the last 7 backups of each system. One is made automatically every day while the app is running.';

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
                    fn () => Backup::apply($this->system(), (string) $data['file']->get(), Staff::name()), 'Backup restored', 'Nothing was changed.')),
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
                .'for example, stock already taken for a sale that is gone. To keep all five in step, restore each one to the same "All systems" backup. '
                .'The current data is saved on this computer first, so you can undo this.')
            ->modalSubmitActionLabel('Restore this backup')
            ->action(fn (array $arguments) => $this->attempt(
                fn () => Backup::restore($this->system(), (string) ($arguments['id'] ?? ''), (bool) ($arguments['here'] ?? false), Staff::name()),
                'Backup restored', 'Nothing was changed.'));
    }

    private function attempt(callable $do, ?string $success, string $otherwise): void
    {
        try {
            $do();
            if ($success !== null) {
                Notification::make()->title($success)->success()->send();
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
            ...($system === 'hq' ? $this->everyFile() : ['latest' => [], 'files' => []]),
        ];
    }

    /** HQ: the last backup of each other system, with a warning when it is old, and every file by date and time. */
    private function everyFile(): array
    {
        $lists = collect(Systems::ALL)->reject(fn ($s) => $s === 'hq')->mapWithKeys(fn ($s) => [$s => Shelf::hq()->list($s)]);

        return [
            'latest' => $lists->map(fn (array $list) => [
                'info' => $list[0] ?? null,
                'late' => $list === [] || Carbon::parse($list[0]['made_at'])->lt(now()->subDays(2)),
            ])->all(),
            'files' => $lists->flatten(1)
                ->when($this->onlySystem !== '', fn ($all) => $all->where('system', $this->onlySystem))
                ->when($this->onlyDate !== '', fn ($all) => $all->filter(fn ($b) => Carbon::parse($b['made_at'])->toDateString() === $this->onlyDate))
                ->sortByDesc('id')->values()->all(),
        ];
    }
}
