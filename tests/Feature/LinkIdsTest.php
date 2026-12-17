<?php

namespace Tests\Feature;

use App\Link\LinkApi;
use App\Link\Sync;
use App\Systems\Procurement\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** SQL Server gives IDs in capitals; between systems they always travel in small letters. */
class LinkIdsTest extends TestCase
{
    public function test_ids_cross_in_small_letters(): void
    {
        $id = '01A26D77-618F-707D-8F15-16A986774925';
        $this->assertSame(
            ['id' => strtolower($id), 'payload' => ['items' => [['product_id' => strtolower($id), 'quantity' => 2]], 'po_number' => 'PO-ABC'], strtolower($id) => 'x'],
            LinkApi::smallIds(['id' => $id, 'payload' => ['items' => [['product_id' => $id, 'quantity' => 2]], 'po_number' => 'PO-ABC'], $id => 'x']),
        );
    }

    public function test_copies_made_with_capital_ids_are_dropped_at_the_next_sync(): void
    {
        $supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 45]);
        Sync::run('accounting');
        $refs = fn () => DB::connection('accounting')->table('link_references')->where('entity_type', 'supplier');
        // What Accounting held after Procurement had sent the same supplier from SQL Server.
        $refs()->insert(['id' => strtoupper($supplier->id), 'source' => 'procurement', 'entity_type' => 'supplier', 'name' => 'Amaron Malaysia', 'active' => true, 'payload' => '{}', 'synced_at' => now()]);
        $this->assertSame(2, $refs()->count());

        Sync::run('accounting');
        $this->assertSame([strtolower($supplier->id)], $refs()->pluck('id')->all());
    }
}
