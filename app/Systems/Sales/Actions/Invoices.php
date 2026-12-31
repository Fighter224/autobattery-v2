<?php

namespace App\Systems\Sales\Actions;

use App\Database\Triggers;
use App\Link\Outbox;
use App\Link\Ref;
use App\Link\Refs;
use App\Support\Locked;
use App\Support\Proofs;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** An invoice: draft → issued (stock leaves, R21) → paid → completed, or cancelled. */
final class Invoices
{
    /** Works out each item's net amount and the invoice totals. */
    public static function recalculate(Invoice $invoice): void
    {
        $subtotal = $discount = 0.0;
        foreach ($invoice->items()->get() as $item) {
            $gross = $item->quantity * (float) $item->unit_price;
            $net = max(0, round($gross - (float) $item->discount, 2));
            $item->update(['net_amount' => $net]);
            $subtotal += $gross;
            $discount += $gross - $net;
        }
        $invoice->update(['subtotal' => round($subtotal, 2), 'discount_total' => round($discount, 2), 'net_total' => round($subtotal - $discount, 2)]);
    }

    /** A battery can be sold once Inventory has given it a selling price. */
    public static function hasPrice(Ref $product): bool
    {
        return (float) ($product->payload['selling_price'] ?? 0) > 0;
    }

    /** $stockChecked: the caller has just checked the branch's stock itself. */
    public static function issue(Invoice $invoice, bool $stockChecked = false): void
    {
        self::expect($invoice, ['draft']);
        if (! $stockChecked) {
            CounterSale::checkStock($invoice->location_ref, $invoice->items()->get());
        }
        DB::connection('sales')->transaction(function () use ($invoice) {
            self::expect($invoice, ['draft'], lock: true);
            self::recalculate($invoice);
            $invoice->load('items.warranty');
            if ($invoice->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Add at least one item.']);
            }
            // Inventory takes each battery of an invoice out of stock once, so it must be on one line.
            if ($double = $invoice->items->pluck('product_ref')->duplicates()->first()) {
                $name = $invoice->items->firstWhere('product_ref', $double)->description;
                throw ValidationException::withMessages(['items' => "$name is on two lines. Keep one line and change its quantity."]);
            }
            foreach ($invoice->items as $item) {
                $product = Refs::get('sales', 'product', $item->product_ref);
                if ($product && ! self::hasPrice($product)) {
                    throw ValidationException::withMessages(['items' => "{$product->name} has no selling price yet. Ask an Inventory manager to set it."]);
                }
                if ($item->warranty) {
                    $item->update(['warranty_expires_at' => now()->addMonthsNoOverflow($item->warranty->duration_months)->toDateString()]);
                }
            }
            $invoice->update(['status' => 'issued', 'issued_at' => now()]);
            Outbox::add('sales', 'inventory', 'invoice.issued', $invoice->id, self::stockPayload($invoice));
        });
    }

    /**
     * Sales takes no part payments: the amount is always everything still owed (the rest, for an invoice part paid before this rule).
     * $proofPath: a picture already saved with Proofs::store. The screens ask for one for e-wallet and bank transfer;
     * payments recorded by the system itself (the demo, older payments) may have none.
     */
    public static function pay(Invoice $invoice, float $amount, string $method, ?string $reference, ?float $tendered, ?int $userId, ?string $proofPath = null): Payment
    {
        $amount = round($amount, 2);
        if ($method === 'cash' && $tendered !== null && $tendered < $amount) {
            throw ValidationException::withMessages(['tendered' => 'Cash received is less than the amount.']);
        }

        return DB::connection('sales')->transaction(function () use ($invoice, $amount, $method, $reference, $tendered, $userId, $proofPath) {
            self::expect($invoice, ['issued'], lock: true); // someone else may have just taken the payment
            if ($invoice->balance() <= 0) {
                throw ValidationException::withMessages(['status' => 'This invoice is already paid.']);
            }
            if ($amount !== $invoice->balance()) {
                throw ValidationException::withMessages(['amount' => 'Invoices are paid in full: RM '.number_format($invoice->balance(), 2).'.']);
            }
            $payment = $invoice->payments()->create([
                'amount' => $amount, 'method' => $method, 'reference_no' => $reference, 'tendered' => $method === 'cash' ? $tendered : null,
                'paid_at' => now(), 'recorded_by' => $userId, 'proof_path' => $proofPath,
            ]);
            if ($proofPath !== null) {
                Proofs::shareWithHq('sales', $proofPath);
            }
            Locked::fresh($invoice); // the trigger payments_update_invoice has added the payment and marked the invoice paid
            Triggers::expect($invoice->payment_status === 'paid', 'Sales');

            return $payment;
        });
    }

    /** The invoice number of an earlier payment with the same reference number, to warn about a slip used twice. */
    public static function referenceUsed(?string $reference): ?string
    {
        $reference = trim((string) $reference);

        return $reference === '' ? null : Payment::where('reference_no', $reference)->with('invoice')->first()?->invoice?->invoice_number;
    }

    public static function complete(Invoice $invoice): void
    {
        self::expect($invoice, ['issued']);
        if ($invoice->balance() > 0) {
            throw ValidationException::withMessages(['status' => 'The customer still owes RM '.number_format($invoice->balance(), 2).'.']);
        }
        $invoice->update(['status' => 'completed', 'completed_at' => now()]);
    }

    /** A draft is simply cancelled. An issued invoice without payments is cancelled and its stock goes back. */
    public static function cancel(Invoice $invoice): void
    {
        DB::connection('sales')->transaction(function () use ($invoice) {
            self::expect($invoice, ['draft', 'issued'], lock: true); // someone else may have just taken a payment
            if ((float) $invoice->paid_total > 0) {
                throw ValidationException::withMessages(['status' => 'This invoice has payments and cannot be cancelled.']);
            }
            $wasIssued = $invoice->status === 'issued';
            $invoice->update(['status' => 'cancelled']);
            if ($wasIssued) {
                Outbox::add('sales', 'inventory', 'invoice.cancelled', $invoice->id, self::stockPayload($invoice));
            }
        });
    }

    private static function stockPayload(Invoice $invoice): array
    {
        return [
            'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'location_id' => $invoice->location_ref,
            'issued_at' => $invoice->issued_at?->toDateTimeString(), // the stock movement gets the time of the sale, also when Inventory was off
            'items' => $invoice->items()->get()->map(fn ($i) => ['product_id' => $i->product_ref, 'quantity' => $i->quantity])->all(),
        ];
    }

    /** $lock: inside a transaction, read the invoice again first and hold it. */
    private static function expect(Invoice $invoice, array $statuses, bool $lock = false): void
    {
        if ($lock) {
            Locked::fresh($invoice);
        }
        if (! in_array($invoice->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This invoice is '.strtolower(Invoice::STATUSES[$invoice->status]).'.']);
        }
    }
}
