<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierPayments;

use App\Filament\ProofPicture;
use App\Link\Refs;
use App\Systems\Accounting\Models\SupplierPayment;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SupplierPaymentResource extends Resource
{
    protected static ?string $model = SupplierPayment::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|\UnitEnum|null $navigationGroup = 'Suppliers';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('paid_at')->label('Paid on')->date()->sortable(),
            TextColumn::make('bill.bill_number')->label('Supplier invoice')->searchable()->weight('semibold'),
            TextColumn::make('bill.supplier_ref')->label('Supplier')->formatStateUsing(fn ($state) => Refs::name('accounting', 'supplier', $state)),
            TextColumn::make('method')->badge()->formatStateUsing(fn ($state) => SupplierPayment::METHODS[$state]),
            TextColumn::make('reference_no')->label('Reference')->placeholder('—'),
            TextColumn::make('amount')->money('MYR', locale: 'ms_MY')->alignEnd(),
        ])->modifyQueryUsing(fn ($query) => $query->with('bill'))
            ->filters([SelectFilter::make('method')->options(SupplierPayment::METHODS)])
            ->recordActions([ProofPicture::action(fn () => 'No picture was added.')])->defaultSort('paid_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListSupplierPayments::route('/')];
    }
}
