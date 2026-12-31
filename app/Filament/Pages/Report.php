<?php

namespace App\Filament\Pages;

use App\Support\SystemReport;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/** Reports: one per system, made by a stored procedure in that system's own database (App\Database\Procedures). */
class Report extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'report';

    protected string $view = 'filament.pages.report';

    public string $from = '';

    public string $to = '';

    /** Location id, or empty for all. */
    public string $location = '';

    /** Type of location, or empty for all (HQ). */
    public string $type = '';

    public function mount(): void
    {
        [$this->from, $this->to] = [now()->startOfMonth()->toDateString(), today()->toDateString()];
    }

    private static function system(): string
    {
        return Filament::getCurrentPanel()->getId();
    }

    public static function getNavigationLabel(): string
    {
        return SystemReport::title(self::system());
    }

    public function getTitle(): string
    {
        return SystemReport::title(self::system());
    }

    protected function getViewData(): array
    {
        $choices = $this->only(['from', 'to', 'location', 'type']);

        return SystemReport::make(self::system(), $choices) + [
            'locations' => SystemReport::locations(self::system()), 'types' => SystemReport::TYPES,
            'printUrl' => route('documents.report', ['system' => self::system()] + array_filter($choices)),
        ];
    }
}
