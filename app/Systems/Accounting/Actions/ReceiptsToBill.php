<?php

namespace App\Systems\Accounting\Actions;

use App\Systems\Accounting\Models\SupplierBill;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Event from Procurement: goods were received (R25). Keeps the receipt and makes its bills straight away:
 * - a goods bill for the good units, to pay by the supplier's payment terms;
 * - if some units were defective, a defect bill as a record of them (status "record", never paid).
 * The bills of one receipt have fixed ids made from the receipt id, so the same event twice never makes a second bill.
 */
final class ReceiptsToBill
{
    public static function store(array $p): void
    {
        DB::connection('accounting')->transaction(function () use ($p) {
            self::keepReceipt($p);
            self::goodsBill($p);
            self::defectBill($p);
        });
    }

    /** The id of the goods or defects bill of a receipt. */
    public static function billId(string $receiptId, string $kind): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "autobattery:supplier-bill:$kind:".strtolower($receiptId))->toString();
    }

    private static function keepReceipt(array $p): void
    {
        $db = DB::connection('accounting');
        // The supplier may be new and not copied yet: keep it, the next supplier sync fills in the rest.
        if (! $db->table('link_references')->where('id', $p['supplier_id'])->exists()) {
            $db->table('link_references')->insert([
                'id' => $p['supplier_id'], 'source' => 'procurement', 'entity_type' => 'supplier', 'code' => null,
                'name' => $p['supplier_name'], 'active' => true, 'payload' => json_encode(['payment_terms_days' => $p['payment_terms_days']]), 'synced_at' => now(),
            ]);
        }
        $db->table('link_references')->updateOrInsert(['id' => $p['receipt_id']], [
            'source' => 'procurement', 'entity_type' => 'receipt', 'code' => $p['receipt_number'],
            'name' => $p['receipt_number'].' · '.$p['supplier_name'].' · RM '.number_format((float) $p['total_cost'], 2),
            'active' => true, 'payload' => json_encode($p), 'synced_at' => now(),
        ]);
    }

    /** The bill to pay for the good units: numbered with the supplier's document, due by the supplier's payment terms. */
    public static function goodsBill(array $p): ?SupplierBill
    {
        $amount = round((float) ($p['good_total'] ?? $p['total_cost']), 2);
        if ($amount <= 0) {
            return null;
        }
        $date = Carbon::parse($p['received_at'])->startOfDay();

        return self::make($p, 'goods', (string) $p['supplier_document'], [
            'amount' => $amount, 'status' => 'unpaid', 'bill_date' => $date->toDateString(),
            'due_date' => $date->copy()->addDays((int) ($p['payment_terms_days'] ?? 30))->toDateString(),
        ]);
    }

    /** The record of the defective units: never paid, not in what is owed. */
    public static function defectBill(array $p): ?SupplierBill
    {
        $amount = round((float) ($p['defect_total'] ?? 0), 2);
        if ($amount <= 0) {
            return null;
        }
        $date = Carbon::parse($p['received_at'])->toDateString();

        return self::make($p, 'defects', $p['supplier_document'].'-DEF', [
            'amount' => $amount, 'status' => 'record', 'bill_date' => $date, 'due_date' => $date,
        ]);
    }

    private static function make(array $p, string $kind, string $number, array $values): ?SupplierBill
    {
        $id = self::billId($p['receipt_id'], $kind);
        if (SupplierBill::whereKey($id)->exists()) {
            return null;
        }
        $bill = new SupplierBill($values + [
            'supplier_ref' => $p['supplier_id'], 'receipt_ref' => $p['receipt_id'], 'kind' => $kind, 'paid_amount' => 0, 'recorded_by' => null,
            'bill_number' => self::number($p, $number),
        ]);
        $bill->id = $id;
        try {
            // A savepoint: if the id is already taken (the same event at the same moment), the rest is kept.
            DB::connection('accounting')->transaction(fn () => $bill->save());
        } catch (UniqueConstraintViolationException $e) {
            if (SupplierBill::whereKey($id)->exists()) {
                return null;
            }
            throw $e;
        }

        return $bill;
    }

    /** The supplier's document number; if the supplier already has a bill with that number, the GRN number is added. */
    private static function number(array $p, string $number): string
    {
        $number = mb_substr(trim($number), 0, 80);
        $taken = fn (string $n) => SupplierBill::where(['supplier_ref' => $p['supplier_id'], 'bill_number' => $n])->exists();
        if (! $taken($number)) {
            return $number;
        }
        $suffix = ' / '.$p['receipt_number'];

        return mb_substr($number, 0, 80 - mb_strlen($suffix)).$suffix;
    }
}
