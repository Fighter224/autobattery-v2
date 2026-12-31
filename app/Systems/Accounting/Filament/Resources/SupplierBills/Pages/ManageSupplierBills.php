<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierBills\Pages;

use App\Filament\ListTabs;
use App\Systems\Accounting\Filament\Resources\SupplierBills\SupplierBillResource;
use App\Systems\Accounting\Models\SupplierBill;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Builder;

/** No "New supplier bill" button: every bill comes from a delivery received in Inventory, through Procurement. */
class ManageSupplierBills extends ManageRecords
{
    use ListTabs;

    protected static string $resource = SupplierBillResource::class;

    protected ?string $subheading = 'Bills from suppliers. Each delivery received in Inventory arrives here with its bill, for the good units only. Open a bill to see defective units, which are not charged.';

    protected function tabChoices(): array
    {
        return ['overdue' => ['Overdue', fn (Builder $query) => $query->whereIn('status', ['unpaid', 'partial'])->where('due_date', '<', today())],
            'unpaid' => ['Unpaid', fn (Builder $query) => $query->whereIn('status', ['unpaid', 'partial'])]]
            + self::choicesOf('status', array_diff_key(SupplierBill::STATUSES, ['partial' => 0]));
    }
}
