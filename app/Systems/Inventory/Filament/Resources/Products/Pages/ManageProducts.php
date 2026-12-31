<?php

namespace App\Systems\Inventory\Filament\Resources\Products\Pages;

use App\Filament\ListTabs;
use App\Support\Alerts;
use App\Systems\Inventory\Filament\Resources\Products\ProductResource;
use App\Systems\Inventory\Models\Product;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Builder;

class ManageProducts extends ManageRecords
{
    use ListTabs;

    protected static string $resource = ProductResource::class;

    protected ?string $subheading = 'The product list Procurement orders from and Sales sells from. A new battery gets its cost from Procurement, then a manager sets its selling price here.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New product')->after(fn (Product $record) => Alerts::productAdded($record))
            ->successNotificationTitle('Product added. Procurement is told to add its cost.')];
    }

    protected function tabChoices(): array
    {
        return ['needs-price' => ['Needs price', fn (Builder $query) => $query->where('selling_price', '<=', 0)]] + self::choicesOf('brand', Product::distinct()->orderBy('brand')->pluck('brand', 'brand')->all());
    }
}
