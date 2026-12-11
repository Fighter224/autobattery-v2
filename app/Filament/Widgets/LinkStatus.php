<?php

namespace App\Filament\Widgets;

use App\Link\Outbox;
use App\Link\Sync;
use App\Support\Systems;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** On every system except HQ: what it copies from the others, and what it still has to send. */
class LinkStatus extends Widget
{
    protected string $view = 'filament.widgets.link-status';

    protected int|string|array $columnSpan = 'full';

    public function syncNow(): void
    {
        $lines = Sync::run($this->system());
        Notification::make()->title('Sync finished')->body(implode("\n", $lines) ?: 'Nothing to do.')->success()->send();
    }

    protected function getViewData(): array
    {
        $system = $this->system();
        $db = DB::connection($system);
        $feeds = [];
        foreach (Sync::SUBSCRIPTIONS[$system] as [$source, $feed, $entity]) {
            $cursor = $db->table('link_cursors')->where(['source' => $source, 'feed' => $feed])->first();
            $feeds[] = [
                'source' => Systems::label($source), 'feed' => $feed,
                'count' => $entity ? $db->table('link_references')->where(['source' => $source, 'entity_type' => $entity, 'active' => true])->count()
                    : $db->table('users')->whereNotNull('staff_uuid')->where('active', true)->count(),
                'last_success' => $cursor?->last_success_at ? Carbon::parse($cursor->last_success_at)->diffForHumans() : null,
                'error' => $cursor?->last_error,
            ];
        }

        return [
            'feeds' => $feeds,
            'received' => $system === 'accounting' ? $db->table('link_references')->where('entity_type', 'receipt')->count() : null,
            'waiting' => Outbox::waiting($system),
            'lastError' => $db->table('link_outbox')->where('status', 'failed')->orderByDesc('id')->value('last_error'),
        ];
    }

    private function system(): string
    {
        return Filament::getCurrentPanel()->getId();
    }
}
