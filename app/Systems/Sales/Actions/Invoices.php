<?php

namespace App\Systems\Sales\Actions;

use App\Link\Outbox;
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

    public static function issue(Invoice $invoice): void
    {
        self::expect($invoice, ['draft']);
        DB::connection('sales')->transaction(function () use ($invoice) {
            self::recalculate($invoice);
            $invoice->load('items.warranty');
            if ($invoice->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Add at least one item.']);
            }
            foreach ($invoice->items as $item) {
                if ($item->warranty) {
                    $item->update(['warranty_expires_at' => now()->addMonths($item->warranty->duration_months)->toDateString()]);
                }
            }
            $invoice->update(['status' => 'issued', 'issued_at' => now()]);
            Outbox::add('sales', 'inventory', 'invoice.issued', $invoice->id, self::stockPayload($invoice));
        });
    }

    /**
     * $proofPath: a picture already saved with Proofs::store. The screens ask for one for e-wallet and bank transfer;
     * payments recorded by the system itself (the demo, older payments) may have none.
     */
    public static function pay(Invoice $invoice, float $amount, string $method, ?string $reference, ?float $tendered, ?int $userId, ?string $proofPath = null): Payment
    {
        self::expect($invoice, ['issued']);
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > $invoice->balance()) {
            throw ValidationException::withMessages(['amount' => 'Amount must be more than 0 and at most '.number_format($invoice->balance(), 2).'.']);
        }
        if ($method === 'cash' && $tendered !== null && $tendered < $amount) {
            throw ValidationException::withMessages(['tendered' => 'Cash received is less than the amount.']);
        }

        return DB::connection('sales')->transaction(function () use ($invoice, $amount, $method, $reference, $tendered, $userId, $proofPath) {
            $payment = $invoice->payments()->create([
                'amount' => $amount, 'method' => $method, 'reference_no' => $reference, 'tendered' => $method === 'cash' ? $tendered : null,
                'paid_at' => now(), 'recorded_by' => $userId, 'proof_path' => $proofPath,
            ]);
            if ($proofPath !== null) {
                Proofs::shareWithHq('sales', $proofPath);
            }
            $paid = round((float) $invoice->paid_total + $amount, 2);
            $invoice->update(['paid_total' => $paid, 'payment_status' => $paid >= (float) $invoice->net_total ? 'paid' : 'partial']);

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
        self::expect($invoice, ['draft', 'issued']);
        if ((float) $invoice->paid_total > 0) {
            throw ValidationException::withMessages(['status' => 'This invoice has payments and cannot be cancelled.']);
        }
        DB::connection('sales')->transaction(function () use ($invoice) {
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
            'items' => $invoice->items()->get()->map(fn ($i) => ['product_id' => $i->product_ref, 'quantity' => $i->quantity])->all(),
        ];
    }

    private static function expect(Invoice $invoice, array $statuses): void
    {
        if (! in_array($invoice->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This invoice is '.strtolower(Invoice::STATUSES[$invoice->status]).'.']);
        }
    }
}
