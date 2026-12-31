<?php

namespace App\Systems\Sales\Filament\Pages;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Numbers;
use App\Support\Proofs;
use App\Support\Staff;
use App\Systems\Sales\Actions\CounterSale;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Filament\Resources\Vehicles\VehicleResource;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Payment;
use App\Systems\Sales\Models\Vehicle;
use App\Systems\Sales\Models\Warranty;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/** The counter: customer → batteries → payment, then one button records the whole sale. */
class NewSale extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static string|\UnitEnum|null $navigationGroup = 'Selling';

    protected static ?int $navigationSort = 0;

    protected static ?string $navigationLabel = 'New sale';

    protected static ?string $title = 'New sale';

    protected static ?string $slug = 'new-sale';

    protected string $view = 'filament.pages.new-sale';

    protected ?string $subheading = 'Customer → batteries → payment. Stock and prices come live from Inventory.';

    public ?array $data = [];

    /** Units on hand at the chosen branch, from Inventory (null when it cannot be reached). */
    private ?array $stock = null;

    private ?string $stockFor = null;

    public function mount(): void
    {
        $this->form->fill(['location_ref' => Staff::locationId(), 'walk_in' => false, 'pay_later' => false, 'method' => 'cash',
            'items' => [['quantity' => 1, 'discount' => 0]]]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Wizard::make([
                Step::make('Customer')->icon('heroicon-o-user')->description('Who is buying')->columns(3)->schema([
                    Select::make('location_ref')->label('Branch')->required()->searchable()->live()
                        ->options(fn () => Refs::options('sales', 'location'))
                        // A branch account sells for its own branch only.
                        ->disabled(fn () => Staff::ownBranchOnly())->dehydrated()
                        ->helperText(fn () => Staff::branchNote()),
                    Toggle::make('walk_in')->label('Walk-in customer (no details)')->live()->inline(false),
                    TextEntry::make('spacer')->hiddenLabel()->state(''),
                    Select::make('customer_id')->label('Customer')->searchable()->live()->columnSpan(2)
                        ->required(fn (Get $get) => ! $get('walk_in'))->hidden(fn (Get $get) => $get('walk_in'))
                        ->getSearchResultsUsing(fn (string $search) => Customer::where('active', true)
                            ->where(fn ($q) => $q->where('name', 'like', "%$search%")->orWhere('phone', 'like', "%$search%"))
                            ->limit(30)->get()->mapWithKeys(fn (Customer $c) => [$c->id => $c->name.($c->phone ? " · $c->phone" : '')]))
                        ->getOptionLabelUsing(fn ($value) => Customer::find($value)?->name)
                        ->createOptionForm(CustomerResource::fields())
                        ->createOptionUsing(fn (array $data) => Customer::create($data)->getKey())
                        ->afterStateUpdated(fn (Set $set, ?string $state) => $set('vehicle_id', Vehicle::where('customer_id', $state)->value('id')))
                        ->helperText('Search by name or phone, or press + to add a new customer.'),
                    Select::make('vehicle_id')->label('Vehicle')->placeholder('No vehicle')
                        ->hidden(fn (Get $get) => $get('walk_in'))->disabled(fn (Get $get) => blank($get('customer_id')))
                        ->options(fn (Get $get) => Vehicle::where('customer_id', $get('customer_id'))->get()->mapWithKeys(fn (Vehicle $v) => [$v->id => $v->label()]))
                        ->createOptionForm(VehicleResource::fields())
                        ->createOptionUsing(fn (array $data, Get $get) => Vehicle::create($data + ['customer_id' => $get('customer_id')])->getKey()),
                ]),
                Step::make('Batteries')->icon('heroicon-o-battery-100')->description('What they buy')->schema([
                    TextEntry::make('stock_note')->hiddenLabel()->color('warning')
                        ->state(fn (Get $get) => $this->stockAt($get('location_ref')) === null
                            ? 'Inventory cannot be reached right now: stock is not shown, and it will be updated when the link is back.' : null)
                        ->visible(fn (Get $get) => $this->stockAt($get('location_ref')) === null),
                    Repeater::make('items')->hiddenLabel()->minItems(1)->columns(12)->live()->addActionLabel('Add another battery')
                        ->schema([
                            Select::make('product_ref')->label('Battery')->required()->searchable()->live()->columnSpan(5)
                                ->options(fn () => $this->batteryOptions($this->data['location_ref'] ?? null))
                                // One line for each battery: for more of the same, raise the quantity.
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                // Out of stock is still listed, so the cashier can tell the customer, but it cannot be chosen.
                                ->disableOptionWhen(fn (string $value) => $this->inStock($value) === 0, merge: true)
                                ->afterStateUpdated(fn (?string $state, Set $set) => $set('unit_price', Refs::get('sales', 'product', $state)?->payload['selling_price'] ?? null)),
                            TextInput::make('quantity')->label('Qty')->integer()->minValue(1)->default(1)->required()->live(onBlur: true)->columnSpan(1)
                                ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    $has = $this->inStock($get('product_ref'));
                                    if ($has !== null && (int) $value > $has) {
                                        $fail($has > 0 ? "Only $has in stock at this branch." : 'Out of stock at this branch.');
                                    }
                                }),
                            TextInput::make('unit_price')->label('Price each')->numeric()->minValue(0)->prefix('RM')->required()->live(onBlur: true)->columnSpan(2),
                            TextInput::make('discount')->numeric()->minValue(0)->default(0)->prefix('RM')->live(onBlur: true)->columnSpan(2),
                            Select::make('warranty_id')->label('Warranty')->columnSpan(2)->placeholder('None')
                                ->options(function (Get $get) {
                                    $brand = Refs::get('sales', 'product', $get('product_ref'))?->payload['brand'] ?? null;
                                    $plans = Warranty::where('active', true)->orderBy('name');
                                    $matching = (clone $plans)->where('battery_brand', $brand)->pluck('name', 'id');

                                    return $matching->isNotEmpty() ? $matching : $plans->pluck('name', 'id');
                                }),
                        ]),
                    TextEntry::make('total_preview')->label('Total')->size('lg')->weight('bold')
                        ->state(fn (Get $get) => Numbers::money(self::total($get('items')))),
                ]),
                Step::make('Payment')->icon('heroicon-o-banknotes')->description('How they pay')->columns(3)->schema([
                    TextEntry::make('to_pay')->label('To pay')->size('lg')->weight('bold')->columnSpanFull()
                        ->state(fn (Get $get) => Numbers::money(self::total($get('items')))),
                    Toggle::make('pay_later')->label('Customer pays later (fleet or workshop account)')->live()->inline(false)->columnSpanFull()
                        ->helperText('Nothing is paid now. The full amount is taken later from Invoices.'),
                    ToggleButtons::make('method')->label('Paid by')->inline()->required()->live()->columnSpanFull()
                        ->visible(fn (Get $get) => ! $get('pay_later'))
                        ->options(Payment::METHODS)
                        ->icons(['cash' => 'heroicon-o-banknotes', 'card' => 'heroicon-o-credit-card', 'transfer' => 'heroicon-o-building-library', 'ewallet' => 'heroicon-o-device-phone-mobile']),
                    TextInput::make('tendered')->label('Cash received')->numeric()->prefix('RM')->live(onBlur: true)
                        ->visible(fn (Get $get) => $get('method') === 'cash' && ! $get('pay_later')),
                    TextEntry::make('change')->label('Change to give')->weight('bold')->color('success')
                        ->visible(fn (Get $get) => $get('method') === 'cash' && ! $get('pay_later'))
                        ->state(fn (Get $get) => filled($get('tendered')) ? Numbers::money(max(0, (float) $get('tendered') - self::total($get('items')))) : '—'),
                    InvoiceResource::referenceField(fn (Get $get) => ! $get('pay_later')),
                    InvoiceResource::proofField(fn (Get $get) => ! $get('pay_later'))->columnSpan(2),
                    Textarea::make('notes')->rows(2)->columnSpanFull(),
                ]),
            ])->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" size="lg" icon="heroicon-o-check-circle">Complete sale</x-filament::button>'))),
        ]);
    }

    public function complete(): void
    {
        $data = $this->form->getState();
        if (Staff::ownBranchOnly() && ! Staff::locationId()) {
            Notification::make()->title(Staff::NO_BRANCH)->danger()->send();

            return;
        }
        $data['location_ref'] = Staff::branchFor($data['location_ref'] ?? null);
        if (($data['method'] ?? null) === 'cash' && ! ($data['pay_later'] ?? false) && filled($data['tendered'] ?? null)
            && (float) $data['tendered'] < self::total($data['items'])) {
            Notification::make()->title('Cash received is less than the total.')->danger()->send();

            return;
        }
        try {
            // The picture is kept only when money is taken now, by a method other than cash.
            $paysNow = ! ($data['pay_later'] ?? false);
            $proof = $paysNow && ($data['method'] ?? 'cash') !== 'cash' ? ($data['proof'] ?? null) : null;
            $invoice = Act::run(fn () => Proofs::with('sales', $proof,
                fn (?string $path) => CounterSale::complete(['proof_path' => $path] + $data, Staff::id())), 'Sale recorded');
        } catch (Halt) {
            return;
        }

        $change = $paysNow && ($data['method'] ?? 'cash') === 'cash' && filled($data['tendered'] ?? null) ? (float) $data['tendered'] - (float) $invoice->net_total : 0;
        $notice = Notification::make()->success()->title("$invoice->invoice_number · ".Numbers::money($invoice->net_total))
            ->body(match (true) {
                $invoice->status !== 'completed' => 'Still to pay: '.Numbers::money($invoice->balance()).'. Take the full payment later from Invoices.',
                $change > 0 => 'Change to give: '.Numbers::money($change),
                default => 'Paid and completed. Inventory has taken the batteries out of stock.',
            });
        ($change > 0 ? $notice->persistent() : $notice)->send();
        // The invoice opens by itself, ready to print for the customer.
        $this->redirect(InvoiceResource::openUrl($invoice));
    }

    private function stockAt(?string $locationId): ?array
    {
        if ($this->stockFor !== $locationId) {
            $this->stock = CounterSale::stockAt($locationId);
            $this->stockFor = $locationId;
        }

        return $this->stock;
    }

    /** Units of a battery at the chosen branch. Null when no battery is chosen or Inventory cannot be reached. */
    private function inStock(?string $productId): ?int
    {
        $stock = blank($productId) ? null : $this->stockAt($this->data['location_ref'] ?? null);

        return $stock === null ? null : max(0, $stock[$productId] ?? 0);
    }

    /** Batteries in stock at the branch first, with how many are there and the price. */
    private function batteryOptions(?string $locationId): array
    {
        $stock = $this->stockAt($locationId);
        $options = [];
        foreach (Refs::all('sales', 'product')->where('active', true)->sortBy('name') as $p) {
            if (! Invoices::hasPrice($p)) {
                continue; // Inventory has not set its selling price yet
            }
            $has = $stock === null ? null : max(0, $stock[$p->id] ?? 0);
            $label = $p->name.' · '.Numbers::money($p->payload['selling_price'] ?? 0).($has === null ? '' : ($has > 0 ? " · $has in stock" : ' · out of stock'));
            $options[$has === 0 ? 'Not in stock at this branch' : 'In stock'][$p->id] = $label;
        }

        return array_filter(['In stock' => $options['In stock'] ?? [], 'Not in stock at this branch' => $options['Not in stock at this branch'] ?? []]);
    }

    private static function total(?array $items): float
    {
        return round(array_sum(array_map(fn ($i) => max(0, (int) ($i['quantity'] ?? 0) * (float) ($i['unit_price'] ?? 0) - (float) ($i['discount'] ?? 0)), $items ?? [])), 2);
    }
}
