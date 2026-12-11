<?php

namespace App\Systems\Accounting\Actions;

use Illuminate\Support\Facades\DB;

/** Event from Procurement: goods were received, so a supplier bill is expected for them (R25). */
final class ReceiptsToBill
{
    public static function store(array $p): void
    {
        // The supplier may be new and not copied yet: keep it, the next supplier sync fills in the rest.
        if (! DB::connection('accounting')->table('link_references')->where('id', $p['supplier_id'])->exists()) {
            DB::connection('accounting')->table('link_references')->insert([
                'id' => $p['supplier_id'], 'source' => 'procurement', 'entity_type' => 'supplier', 'code' => null,
                'name' => $p['supplier_name'], 'active' => true, 'payload' => json_encode(['payment_terms_days' => $p['payment_terms_days']]), 'synced_at' => now(),
            ]);
        }
        DB::connection('accounting')->table('link_references')->updateOrInsert(['id' => $p['receipt_id']], [
            'source' => 'procurement', 'entity_type' => 'receipt', 'code' => $p['receipt_number'],
            'name' => $p['receipt_number'].' · '.$p['supplier_name'].' · RM '.number_format((float) $p['total_cost'], 2),
            'active' => true, 'payload' => json_encode($p), 'synced_at' => now(),
        ]);
    }
}
