<?php

namespace App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\ListTabs;
use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Systems\Procurement\Models\PurchaseOrder;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ManagePurchaseOrders extends ManageRecords
{
    use ListTabs;

    protected static string $resource = PurchaseOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New purchase order')->modalWidth('5xl')
            ->mutateDataUsing(fn (array $data) => $data + [
                'po_number' => Numbers::next(PurchaseOrder::class, 'po_number', 'PO'), 'status' => 'draft', 'created_by' => Staff::id(),
            ])
            ->modalSubmitActionLabel(fn () => $this->ordersNow() ? 'Place order' : 'Save draft')
            ->createAnotherAction(fn (Action $action) => $action->label(fn () => $this->ordersNow() ? 'Place order & start another' : 'Save draft & start another'))
            // The products are saved by now, so the order can be placed.
            ->after(function (PurchaseOrder $record) {
                if (! $this->ordersNow()) {
                    return;
                }
                try {
                    PurchaseOrders::markOrdered($record);
                } catch (ValidationException $e) {
                    Notification::make()->title('Not ordered')->body(implode(' ', Arr::flatten($e->errors())))->danger()->send();
                }
            })
            ->successNotificationTitle(fn (?PurchaseOrder $record) => $record?->status === 'ordered'
                ? "{$record->po_number} ordered. Inventory is told automatically." : "{$record?->po_number} saved as a draft. Inventory is not told yet.")];
    }

    /** The choice made in the open "New purchase order" form. */
    private function ordersNow(): bool
    {
        return (Arr::last($this->mountedActions ?? [])['data']['next_step'] ?? null) === 'order';
    }
}
