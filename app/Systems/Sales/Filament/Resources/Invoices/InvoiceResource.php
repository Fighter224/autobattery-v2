<?php

namespace App\Systems\Sales\Filament\Resources\Invoices;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use App\Systems\Sales\Filament\Resources\Vehicles\VehicleResource;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Payment;
use App\Systems\Sales\Models\Vehicle;
use App\Systems\Sales\Models\Warranty;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static string|\UnitEnum|null $navigationGroup = 'Selling';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'invoice_number';

    /** Branch accounts see their own branch's invoices; managers and HQ see every branch. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(Staff::ownBranchOnly(), fn (Builder $q) => $q->where('location_ref', Staff::locationId() ?? '-'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->columnSpanFull()->schema([
                Select::make('customer_id')->label('Customer')->required()->searchable()->live()
                    ->relationship('customer', 'name', fn ($query) => $query->where('active', true))
                    ->getOptionLabelFromRecordUsing(fn (Customer $c) => $c->name.($c->phone ? " · $c->phone" : ''))
                    ->createOptionForm(CustomerResource::fields())
                    ->afterStateUpdated(fn (Set $set) => $set('vehicle_id', null)),
                Select::make('vehicle_id')->label('Vehicle')->searchable()->placeholder('Counter sale (no vehicle)')
                    ->options(fn (Get $get) => Vehicle::where('customer_id', $get('customer_id'))->get()->mapWithKeys(fn (Vehicle $v) => [$v->id => $v->label()]))
                    ->createOptionForm(VehicleResource::fields())
                    ->createOptionUsing(fn (array $data, Get $get) => Vehicle::create($data + ['customer_id' => $get('customer_id')])->getKey())
                    ->disabled(fn (Get $get) => blank($get('customer_id'))),
                Select::make('location_ref')->label('Branch')->required()->searchable()
                    ->options(fn () => Refs::options('sales', 'location'))->default(fn () => Staff::locationId())
                    ->disabled(fn () => Staff::ownBranchOnly())->dehydrated(),
            ]),
            Repeater::make('items')->relationship()->columnSpanFull()->label('Items')->minItems(1)->defaultItems(1)->columns(12)
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => $data + ['net_amount' => 0])
                ->schema([
                    Select::make('product_ref')->label('Battery')->required()->searchable()->live()->columnSpan(4)
                        ->options(fn () => Refs::options('sales', 'product'))
                        ->afterStateUpdated(function (?string $state, Set $set) {
                            $product = Refs::get('sales', 'product', $state);
                            $set('sku', $product?->code);
                            $set('description', $product?->name);
                            $set('unit_price', $product?->payload['selling_price'] ?? null);
                        }),
                    Hidden::make('sku')->required(),
                    Hidden::make('description')->required(),
                    TextInput::make('quantity')->label('Qty')->integer()->minValue(1)->default(1)->required()->columnSpan(1),
                    TextInput::make('unit_price')->label('Price')->numeric()->minValue(0)->prefix('RM')->required()->columnSpan(2),
                    TextInput::make('discount')->numeric()->minValue(0)->default(0)->prefix('RM')->columnSpan(2),
                    Select::make('warranty_id')->label('Warranty')->columnSpan(3)
                        ->options(function (Get $get) {
                            $brand = Refs::get('sales', 'product', $get('product_ref'))?->payload['brand'] ?? null;

                            return Warranty::where('active', true)->when($brand, fn ($q) => $q->where('battery_brand', $brand))->orderBy('name')->pluck('name', 'id');
                        }),
                ]),
            Textarea::make('notes')->rows(2)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('invoice_number')->label('Invoice'),
                TextEntry::make('customer.name')->label('Customer'),
                TextEntry::make('vehicle.plate_number')->label('Vehicle')->placeholder('Counter sale'),
                TextEntry::make('location_ref')->label('Branch')->formatStateUsing(fn ($state) => Refs::name('sales', 'location', $state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Invoice::STATUSES[$state]),
                TextEntry::make('issued_at')->dateTime()->placeholder('Not issued'),
                TextEntry::make('net_total')->label('Total')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('balance')->label('Still to pay')->state(fn (Invoice $r) => $r->balance())->money('MYR', locale: 'ms_MY'),
            ]),
            RepeatableEntry::make('items')->columns(6)->schema([
                TextEntry::make('description')->label('Battery')->columnSpan(2),
                TextEntry::make('quantity')->label('Qty'),
                TextEntry::make('unit_price')->label('Price')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('net_amount')->label('Amount')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('warranty_expires_at')->label('Warranty until')->date()->placeholder(fn ($record) => $record->warranty?->name ?? 'No warranty'),
            ]),
            RepeatableEntry::make('payments')->columns(4)->placeholder('No payments yet.')->schema([
                TextEntry::make('paid_at')->dateTime(),
                TextEntry::make('method')->formatStateUsing(fn ($state) => Payment::METHODS[$state]),
                TextEntry::make('reference_no')->label('Reference')->placeholder('—'),
                TextEntry::make('amount')->money('MYR', locale: 'ms_MY'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('invoice_number')->label('Invoice')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('customer.name')->label('Customer')->searchable(),
            TextColumn::make('vehicle.plate_number')->label('Vehicle')->searchable()->placeholder('—'),
            TextColumn::make('location_ref')->label('Branch')->formatStateUsing(fn ($state) => Refs::name('sales', 'location', $state))->toggleable(),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Invoice::STATUSES[$state])
                ->color(fn ($state) => match ($state) {
                    'draft' => 'gray', 'issued' => 'info', 'completed' => 'success', default => 'danger'
                }),
            TextColumn::make('net_total')->label('Total')->money('MYR', locale: 'ms_MY')->alignEnd()->sortable(),
            TextColumn::make('payment_status')->label('Payment')->badge()->formatStateUsing(fn ($state) => ucfirst($state))
                ->color(fn ($state) => match ($state) {
                    'paid' => 'success', 'partial' => 'warning', default => 'gray'
                }),
            TextColumn::make('issued_at')->label('Issued')->dateTime()->sortable()->placeholder('—'),
        ])->modifyQueryUsing(fn ($query) => $query->with(['customer', 'vehicle']))
            ->filters([
                SelectFilter::make('status')->options(Invoice::STATUSES),
                SelectFilter::make('customer_id')->label('Customer')->relationship('customer', 'name')->searchable(),
                SelectFilter::make('location_ref')->label('Branch')->options(fn () => Refs::options('sales', 'location'))->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('issue')->label('Issue')->icon('heroicon-o-paper-airplane')->color('info')->requiresConfirmation()
                    ->modalDescription('The invoice can no longer be changed. Inventory takes the batteries out of stock at this branch.')
                    ->visible(fn (Invoice $r) => $r->status === 'draft')
                    ->action(fn (Invoice $r) => Act::run(fn () => Invoices::issue($r), 'Invoice issued. Inventory has been told.')),
                Action::make('pay')->label('Take payment')->icon('heroicon-o-banknotes')->color('success')
                    ->visible(fn (Invoice $r) => $r->status === 'issued' && $r->balance() > 0)
                    ->fillForm(fn (Invoice $r) => ['amount' => $r->balance(), 'method' => 'cash'])
                    ->schema([
                        TextInput::make('amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
                        Select::make('method')->options(Payment::METHODS)->required()->live()->native(false),
                        TextInput::make('tendered')->label('Cash received')->numeric()->prefix('RM')->visible(fn (Get $get) => $get('method') === 'cash')
                            ->helperText('Optional. Used to work out the change.'),
                        TextInput::make('reference_no')->label('Reference')->maxLength(100)->visible(fn (Get $get) => $get('method') !== 'cash'),
                    ])
                    ->action(function (Invoice $r, array $data) {
                        $tendered = filled($data['tendered'] ?? null) ? (float) $data['tendered'] : null;
                        $change = $tendered !== null ? $tendered - (float) $data['amount'] : 0;
                        Act::run(fn () => Invoices::pay($r, (float) $data['amount'], $data['method'], $data['reference_no'] ?? null, $tendered, Staff::id()),
                            'Payment recorded'.($change > 0 ? '. Change: '.Numbers::money($change) : ''));
                    }),
                Action::make('complete')->label('Complete')->icon('heroicon-o-check-badge')->color('success')->requiresConfirmation()
                    ->visible(fn (Invoice $r) => $r->status === 'issued' && $r->balance() <= 0)
                    ->action(fn (Invoice $r) => Act::run(fn () => Invoices::complete($r), 'Invoice completed')),
                ActionGroup::make([
                    EditAction::make()->visible(fn (Invoice $r) => $r->status === 'draft')->modalWidth('6xl')
                        ->after(fn (Invoice $record) => Invoices::recalculate($record)),
                    Action::make('cancel')->label('Cancel invoice')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->modalDescription('If the invoice was issued, Inventory puts the batteries back into stock.')
                        ->visible(fn (Invoice $r) => in_array($r->status, ['draft', 'issued'], true) && (float) $r->paid_total == 0.0)
                        ->action(fn (Invoice $r) => Act::run(fn () => Invoices::cancel($r), 'Invoice cancelled')),
                ]),
            ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageInvoices::route('/')];
    }
}
