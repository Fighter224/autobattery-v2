<?php

namespace App\Filament\Widgets;

use App\Link\Link;
use App\Support\Numbers;
use App\Support\Systems;
use Filament\Widgets\Widget;
use Throwable;

/** On the HQ dashboard: live figures from all five systems, through the data link. */
class SystemsOverview extends Widget
{
    protected string $view = 'filament.widgets.systems-overview';

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected function getViewData(): array
    {
        $systems = [];
        foreach (Systems::ALL as $system) {
            $row = ['label' => Systems::label($system), 'colour' => Systems::colour($system), 'online' => true, 'metrics' => [], 'waiting' => 0, 'error' => null];
            try {
                $summary = Link::call($system, 'summary');
                $row['metrics'] = array_map(fn ($m) => $m + ['text' => $m['format'] === 'money' ? Numbers::money($m['value']) : number_format((float) $m['value'])], $summary['metrics']);
                $row['waiting'] = $summary['waiting_events'] ?? 0;
            } catch (Throwable $e) {
                $row['online'] = false;
                $row['error'] = $e->getMessage();
            }
            $systems[] = $row;
        }

        return ['systems' => $systems];
    }
}
