<?php

namespace App\Systems\Sales\Filament\Resources\Payments;

use App\Support\Staff;
use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Models\Payment;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|\UnitEnum|null $navigationGroup = 'Selling';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    /** Branch accounts see payments taken at their own branch. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(Staff::ownBranchOnly(),
            fn (Builder $q) => $q->whereHas('invoice', fn (Builder $i) => $i->where('location_ref', Staff::locationId() ?? '-')));
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('paid_at')->label('When')->dateTime()->sortable(),
            TextColumn::make('invoice.invoice_number')->label('Invoice')->searchable()->weight('semibold'),
            TextColumn::make('invoice.customer.name')->label('Customer')->searchable(),
            TextColumn::make('method')->badge()->formatStateUsing(fn ($state) => Payment::METHODS[$state]),
            TextColumn::make('reference_no')->label('Reference')->placeholder('—'),
            TextColumn::make('amount')->money('MYR', locale: 'ms_MY')->alignEnd(),
            IconColumn::make('proof_path')->label('Picture')->boolean()->state(fn (Payment $r) => filled($r->proof_path))
                ->trueIcon('heroicon-o-photo')->falseIcon('heroicon-o-minus')->falseColor('gray'),
        ])->modifyQueryUsing(fn ($query) => $query->with('invoice.customer'))
            ->filters([SelectFilter::make('method')->options(Payment::METHODS)])
            ->recordActions([InvoiceResource::pictureAction()])->defaultSort('paid_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPayments::route('/')];
    }
}
