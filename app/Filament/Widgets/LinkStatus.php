<?php

namespace App\Filament\Widgets;

use App\Link\LinkUnavailable;
use App\Link\Outbox;
use App\Link\Refs;
use App\Link\Sync;
use App\Support\Systems;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;

/** On every system except HQ: what it reads from the others and whether they answer, and what it still has to send. */
class LinkStatus extends Widget
{
    protected string $view = 'filament.widgets.link-status';

    protected int|string|array $columnSpan = 'full';

    public function syncNow(): void
    {
        $lines = Sync::run($this->system());
        Notification::make()->title('Checked')->body(implode("\n", $lines) ?: 'Nothing was waiting to be sent.')->success()->send();
    }

    protected function getViewData(): array
    {
        $system = $this->system();
        $names = ['location' => 'locations', 'staff' => 'staff', 'product' => 'products', 'supplier' => 'suppliers', 'cost' => 'battery costs', 'order' => 'orders to receive', 'defect' => 'defects'];
        $lists = array_map(function (string $entity) use ($names) {
            try {
                $count = Refs::fetch($entity)->where('active', true)->count();
            } catch (LinkUnavailable) {
                $count = null;
            }

            return ['source' => Systems::label(Refs::owner($entity)), 'list' => $names[$entity], 'count' => $count];
        }, Refs::USES[$system]);

        return [
            'lists' => $lists,
            'waiting' => Outbox::waiting($system),
            'lastError' => DB::connection($system)->table('link_outbox')->where('status', 'failed')->orderByDesc('id')->value('last_error'),
        ];
    }

    private function system(): string
    {
        return Filament::getCurrentPanel()->getId();
    }
}
