<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierBills;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Accounting\Models\SupplierPayment;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class SupplierBillResource extends Resource
{
    protected static ?string $model = SupplierBill::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Suppliers';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'bill_number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('receipt_ref')->label('Goods received (from Procurement)')->columnSpanFull()->searchable()->live()
                ->options(fn (?SupplierBill $record) => self::receiptsToBill($record?->receipt_ref))
                ->placeholder('Not for a delivery')
                ->helperText('Choosing a delivery fills in the supplier, amount and due date.')
                ->afterStateUpdated(function (?string $state, Set $set, Get $get) {
                    $p = Refs::get('accounting', 'receipt', $state)?->payload;
                    if (! $p) {
                        return;
                    }
                    $set('supplier_ref', $p['supplier_id']);
                    $set('amount', $p['total_cost']);
                    $billDate = $get('bill_date') ?: today()->toDateString();
                    $set('due_date', Carbon::parse($billDate)->addDays((int) ($p['payment_terms_days'] ?? 30))->toDateString());
                }),
            Grid::make(2)->columnSpanFull()->schema([
                Select::make('supplier_ref')->label('Supplier')->required()->searchable()->options(fn () => Refs::options('accounting', 'supplier', false)),
                TextInput::make('bill_number')->label('Supplier invoice number')->required()->maxLength(80),
                DatePicker::make('bill_date')->required()->default(today()),
                DatePicker::make('due_date')->required()->default(today()->addDays(30))->afterOrEqual('bill_date'),
                TextInput::make('amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
            ]),
        ]);
    }

    /** Deliveries Procurement sent us that have no bill yet (plus the one already on this bill). */
    private static function receiptsToBill(?string $keep): array
    {
        $billed = SupplierBill::whereNotNull('receipt_ref')->where('status', '!=', 'void')->pluck('receipt_ref')->all();

        return collect(Refs::options('accounting', 'receipt', false))->filter(fn ($label, $id) => $id === $keep || ! in_array($id, $billed, true))->all();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('bill_number')->label('Supplier invoice'),
                TextEntry::make('supplier_ref')->label('Supplier')->formatStateUsing(fn ($state) => Refs::name('accounting', 'supplier', $state)),
                TextEntry::make('receipt_ref')->label('Goods received')->formatStateUsing(fn ($state) => Refs::name('accounting', 'receipt', $state))->placeholder('—'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => SupplierBill::STATUSES[$state]),
                TextEntry::make('bill_date')->date(),
                TextEntry::make('due_date')->date(),
                TextEntry::make('amount')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('outstanding')->label('Still to pay')->state(fn (SupplierBill $r) => $r->outstanding())->money('MYR', locale: 'ms_MY'),
            ]),
            RepeatableEntry::make('payments')->columns(4)->placeholder('No payments yet.')->schema([
                TextEntry::make('paid_at')->date(),
                TextEntry::make('method')->formatStateUsing(fn ($state) => SupplierPayment::METHODS[$state]),
                TextEntry::make('reference_no')->label('Reference')->placeholder('—'),
                TextEntry::make('amount')->money('MYR', locale: 'ms_MY'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('bill_number')->label('Supplier invoice')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('supplier_ref')->label('Supplier')->formatStateUsing(fn ($state) => Refs::name('accounting', 'supplier', $state)),
            TextColumn::make('receipt_ref')->label('Goods received')->formatStateUsing(fn ($state) => Refs::get('accounting', 'receipt', $state)?->code)->placeholder('—'),
            TextColumn::make('bill_date')->date()->sortable(),
            TextColumn::make('due_date')->date()->sortable()
                ->color(fn (SupplierBill $r) => in_array($r->status, ['unpaid', 'partial'], true) && $r->due_date->isPast() ? 'danger' : null),
            TextColumn::make('amount')->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('paid_amount')->label('Paid')->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => SupplierBill::STATUSES[$state])
                ->color(fn ($state) => match ($state) {
                    'paid' => 'success', 'partial' => 'warning', 'void' => 'gray', default => 'danger'
                }),
        ])->filters([
            SelectFilter::make('status')->options(SupplierBill::STATUSES),
            SelectFilter::make('supplier_ref')->label('Supplier')->options(fn () => Refs::options('accounting', 'supplier', false))->searchable(),
            Filter::make('overdue')->query(fn ($query) => $query->whereIn('status', ['unpaid', 'partial'])->where('due_date', '<', today())),
        ])->recordActions([
            ViewAction::make(),
            Action::make('pay')->label('Pay')->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn (SupplierBill $r) => in_array($r->status, ['unpaid', 'partial'], true))
                ->fillForm(fn (SupplierBill $r) => ['amount' => $r->outstanding(), 'method' => 'transfer', 'paid_at' => today()->toDateString()])
                ->schema([
                    TextInput::make('amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
                    Select::make('method')->options(SupplierPayment::METHODS)->required()->native(false),
                    TextInput::make('reference_no')->label('Reference')->maxLength(80),
                    DatePicker::make('paid_at')->label('Paid on')->required()->maxDate(today()),
                ])
                ->action(fn (SupplierBill $r, array $data) => Act::run(fn () => Bills::pay($r, (float) $data['amount'], $data['method'], $data['reference_no'] ?? null, $data['paid_at'], Staff::id()), 'Payment recorded')),
            ActionGroup::make([
                EditAction::make()->visible(fn (SupplierBill $r) => $r->status === 'unpaid'),
                Action::make('void')->label('Void')->icon('heroicon-o-no-symbol')->color('danger')->requiresConfirmation()
                    ->visible(fn (SupplierBill $r) => $r->status === 'unpaid')
                    ->action(fn (SupplierBill $r) => Act::run(fn () => Bills::void($r), 'Bill voided')),
            ]),
        ])->defaultSort('due_date');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSupplierBills::route('/')];
    }
}
