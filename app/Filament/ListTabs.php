<?php

namespace App\Filament;

use Closure;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tabs above a list: All, then the main choice of that page (status, type, method...), each with how many there are.
 * Longer lists to choose from (location, customer, supplier) are dropdowns above the table instead, see AppServiceProvider.
 * In a link, ?tab=received opens one of them and ?tab=all every record.
 */
trait ListTabs
{
    /**
     * key => [label, fn (Builder $query) => the records of that tab]. Without its own, a page has the statuses of its record.
     *
     * @return array<string, array{string, Closure}>
     */
    protected function tabChoices(): array
    {
        return self::choicesOf('status', static::getResource()::getModel()::STATUSES);
    }

    /** One tab for each value of a column. */
    protected static function choicesOf(string $column, array $options): array
    {
        return collect($options)->map(fn ($label, $value) => [$label, fn (Builder $query) => $query->where($column, $value)])->all();
    }

    protected static function activeChoices(string $yes = 'Active', string $no = 'Inactive'): array
    {
        return ['active' => [$yes, fn (Builder $query) => $query->where('active', true)], 'inactive' => [$no, fn (Builder $query) => $query->where('active', false)]];
    }

    /** What the tabs count: only what this person may see (branch accounts: their own branch). */
    protected function tabRecords(): Builder
    {
        return static::getResource()::getEloquentQuery();
    }

    /** The tab a list opens on. */
    protected function firstTab(): string
    {
        return 'all';
    }

    public function getDefaultActiveTab(): string
    {
        return $this->firstTab();
    }

    /** Counted when shown, so a change made by a button is included, and within the dropdowns chosen above the list. */
    public function getTabs(): array
    {
        $tabs = [];
        foreach (['all' => ['All', fn (Builder $query) => $query]] + $this->tabChoices() as $key => [$label, $only]) {
            $tabs[$key] = Tab::make($label)->modifyQueryUsing($only)->badge(fn () => $only($this->applyFiltersToTableQuery($this->tabRecords()))->count())
                ->badgeColor(fn () => $this->activeTab === $key ? 'primary' : 'gray');
        }

        return $tabs;
    }
}
