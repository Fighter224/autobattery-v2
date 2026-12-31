<?php

namespace App\Systems\Sales\Filament\Resources\Invoices;

use App\Filament\ProofPicture;
use App\Filament\SendToSystem;
use App\Link\Refs;
use App\Support\Act;
use App\Support\Numbers;
use App\Support\Proofs;
use App\Support\Staff;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use App\Systems\Sales\Filament\Resources\Vehicles\VehicleResource;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\InvoiceItem;
use App\Systems\Sales\Models\Payment;
use App\Systems\Sales\Models\Vehicle;
use App\Systems\Sales\Models\Warranty;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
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
                    ->disabled(fn () => Staff::ownBranchOnly())->dehydrated()->helperText(fn () => Staff::branchNote()),
            ]),
            Repeater::make('items')->relationship()->columnSpanFull()->label('Items')->minItems(1)->defaultItems(1)->columns(12)
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => $data + ['net_amount' => 0])
                ->schema([
                    Select::make('product_ref')->label('Battery')->required()->searchable()->live()->columnSpan(4)
                        // One line for each battery: for more of the same, raise the quantity.
                        ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                        // Without a selling price a battery cannot be sold; one already on the draft stays listed.
                        ->options(fn (?InvoiceItem $record) => array_filter(Refs::options('sales', 'product'), fn ($id) => $id === $record?->product_ref
                            || Invoices::hasPrice(Refs::get('sales', 'product', $id)), ARRAY_FILTER_USE_KEY))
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
            // The invoice as it would look on paper, with a Print button.
            ViewEntry::make('document')->hiddenLabel()->columnSpanFull()->view('documents.entry-invoice'),
            RepeatableEntry::make('payments')->label('Payments and pictures')->columns(5)->placeholder('No payments yet.')->schema([
                TextEntry::make('paid_at')->dateTime(),
                TextEntry::make('method')->formatStateUsing(fn ($state) => Payment::METHODS[$state]),
                TextEntry::make('reference_no')->label('Reference')->placeholder('—'),
                TextEntry::make('amount')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('proof_path')->label('Picture')->state(fn (Payment $record) => $record->proof_path ? 'Added' : '—')
                    ->suffixAction(fn () => self::pictureAction()), // a new button for each payment
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('invoice_number')->label('Invoice')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('customer.name')->label('Customer')->searchable(),
            TextColumn::make('vehicle.plate_number')->label('Vehicle')->searchable()->placeholder('—'),
            TextColumn::make('location_ref')->label('Branch')->formatStateUsing(fn ($state) => Refs::name('sales', 'location', $state)),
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
                SelectFilter::make('customer_id')->label('Customer')->relationship('customer', 'name')->searchable(),
                SelectFilter::make('location_ref')->label('Branch')->options(fn () => Refs::options('sales', 'location'))->searchable()
                    ->visible(fn () => ! Staff::ownBranchOnly()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('issue')->label('Issue')->icon('heroicon-o-paper-airplane')->color('info')->requiresConfirmation()
                    ->modalDescription('The invoice can no longer be changed. Inventory takes the batteries out of stock at this branch.')
                    ->visible(fn (Invoice $r) => $r->status === 'draft')
                    ->action(fn (Invoice $r) => Act::run(fn () => Invoices::issue($r), 'Invoice issued. Inventory has been told.')),
                Action::make('pay')->label('Take payment')->icon('heroicon-o-banknotes')->color('success')
                    ->visible(fn (Invoice $r) => $r->status === 'issued' && $r->balance() > 0)
                    ->fillForm(['method' => 'cash'])
                    ->schema([
                        TextEntry::make('to_pay')->label('To pay (in full)')->size('lg')->weight('bold')->state(fn (Invoice $record) => Numbers::money($record->balance())),
                        Select::make('method')->options(Payment::METHODS)->required()->live()->native(false),
                        TextInput::make('tendered')->label('Cash received')->numeric()->prefix('RM')->visible(fn (Get $get) => $get('method') === 'cash')
                            ->helperText('Optional. Used to work out the change.'),
                        self::referenceField(),
                        self::proofField(),
                    ])
                    ->after(fn (Invoice $r, $livewire) => $livewire->redirect(self::openUrl($r)))
                    ->action(function (Invoice $r, array $data) {
                        $tendered = filled($data['tendered'] ?? null) ? (float) $data['tendered'] : null;
                        $amount = $r->balance();
                        $change = $tendered !== null ? $tendered - $amount : 0;
                        Act::run(fn () => Proofs::with('sales', $data['method'] === 'cash' ? null : ($data['proof'] ?? null),
                            fn (?string $proof) => Invoices::pay($r, $amount, $data['method'], $data['reference_no'] ?? null, $tendered, Staff::id(), $proof)),
                            'Payment recorded'.($change > 0 ? '. Change: '.Numbers::money($change) : ''));
                    }),
                Action::make('complete')->label('Complete')->icon('heroicon-o-check-badge')->color('success')->requiresConfirmation()
                    ->visible(fn (Invoice $r) => $r->status === 'issued' && $r->balance() <= 0)
                    ->action(fn (Invoice $r) => Act::run(fn () => Invoices::complete($r), 'Invoice completed')),
                ActionGroup::make([
                    EditAction::make()->visible(fn (Invoice $r) => $r->status === 'draft')->modalWidth('6xl')
                        ->mutateDataUsing(fn (array $data) => ['location_ref' => Staff::branchFor($data['location_ref'] ?? null)] + $data)
                        ->after(fn (Invoice $record) => Invoices::recalculate($record)),
                    Action::make('cancel')->label('Cancel invoice')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->modalDescription('If the invoice was issued, Inventory puts the batteries back into stock.')
                        ->visible(fn (Invoice $r) => in_array($r->status, ['draft', 'issued'], true) && (float) $r->paid_total == 0.0)
                        ->action(fn (Invoice $r) => Act::run(fn () => Invoices::cancel($r), 'Invoice cancelled')),
                    SendToSystem::make('sales', fn (Invoice $r) => [$r->invoice_number.' · '.$r->customer?->name,
                        'invoices?search='.urlencode($r->invoice_number), $r->location_ref]),
                ]),
            ])->defaultSort('created_at', 'desc');
    }

    /** The invoices list with this invoice open, ready to print. */
    public static function openUrl(Invoice $invoice): string
    {
        return self::getUrl(parameters: ['search' => $invoice->invoice_number, 'tab' => 'all', 'tableAction' => 'view', 'tableActionRecord' => $invoice->id]);
    }

    /** Optional for e-wallet and bank transfer, where the picture is the proof. Warns when the number was used before. */
    public static function referenceField(?\Closure $paysNow = null): TextInput
    {
        $paysNow ??= fn () => true;

        return TextInput::make('reference_no')->maxLength(100)->live(onBlur: true)
            ->label(fn (Get $get) => in_array($get('method'), Payment::NEEDS_PICTURE, true) ? 'Reference no. (optional)' : 'Reference (card slip no.)')
            ->visible(fn (Get $get) => filled($get('method')) && $get('method') !== 'cash' && $paysNow($get))
            ->hint(fn (?string $state) => ($used = Invoices::referenceUsed($state)) ? "Already used for invoice $used. Check it is not the same payment." : null)
            ->hintColor('warning')->hintIcon(fn (?string $state) => Invoices::referenceUsed($state) ? 'heroicon-m-exclamation-triangle' : null);
    }

    /** Needed for e-wallet and bank transfer, optional for card, not asked for cash. */
    public static function proofField(?\Closure $paysNow = null): FileUpload
    {
        $paysNow ??= fn () => true;

        return ProofPicture::upload()
            ->visible(fn (Get $get) => filled($get('method')) && $get('method') !== 'cash' && $paysNow($get))
            ->required(fn (Get $get) => in_array($get('method'), Payment::NEEDS_PICTURE, true) && $paysNow($get))
            ->label(fn (Get $get) => $get('method') === 'card' ? 'Picture of the card slip (optional)' : 'Picture of the payment (screenshot or receipt)');
    }

    /** Opens a payment's picture; says why when there is none. */
    public static function pictureAction(): Action
    {
        return ProofPicture::action(fn (Payment $p) => in_array($p->method, Payment::NEEDS_PICTURE, true)
            ? 'No picture (recorded before pictures were added)' : 'No picture was added.')
            ->visible(fn (?Payment $record) => $record && ($record->proof_path || $record->method !== 'cash'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageInvoices::route('/')];
    }
}
