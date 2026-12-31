<?php

namespace Tests\Feature;

use App\Link\LinkApi;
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
}
