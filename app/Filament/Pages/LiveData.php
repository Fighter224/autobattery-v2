<?php

namespace App\Filament\Pages;

use App\Link\Tables;
use App\Support\Systems;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Throwable;

/**
 * Another system's table, read live through the data link each time the page is shown. Nothing is saved here, so when
 * the other system cannot answer the page says "Data can't be fetched" instead of showing old figures.
 */
class LiveData extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-signal';

    protected static ?string $navigationLabel = 'Other systems (live)';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Other systems (live)';

    protected static ?string $slug = 'live';

    protected string $view = 'filament.pages.live-data';

    protected ?string $subheading = 'Read straight from the system that owns the data. Nothing is copied or changed here.';

    /** "owner.table", for example inventory.stock */
    public string $table = '';

    public string $search = '';

    public int $page = 1;

    public function mount(): void
    {
        $this->table = array_key_first($this->tables());
    }

    public function updated(string $property): void
    {
        if ($property === 'table') {
            $this->search = '';
        }
        if ($property !== 'page') {
            $this->page = 1;
        }
    }

    public function goTo(int $page): void
    {
        $this->page = max(1, $page);
    }

    private function tables(): array
    {
        return Tables::offeredTo(Filament::getCurrentPanel()->getId());
    }

    protected function getViewData(): array
    {
        $tables = $this->tables();
        // The browser sends the choice, so only accept a table this system is offered.
        abort_unless(isset($tables[$this->table]), 403);
        [$owner, $name] = explode('.', $this->table);

        $data = $error = null;
        try {
            $data = Tables::ask($owner, Filament::getCurrentPanel()->getId(), ['name' => $name, 'search' => $this->search, 'page' => $this->page]);
        } catch (Throwable $e) {
            report($e);
            $error = $e->getMessage();
        }

        return ['tables' => $tables, 'owner' => Systems::label($owner), 'data' => $data, 'error' => $error,
            'from' => Systems::runsHere($owner) ? 'this computer' : config("autobattery.urls.$owner"), 'time' => now()->format('H:i:s')];
    }
}
