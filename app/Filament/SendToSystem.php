<?php

namespace App\Filament;

use App\Support\Act;
use App\Support\Notices;
use App\Support\Staff;
use App\Support\Systems;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Model;

/**
 * "Send to another system": a short message about this record for the bell of Procurement, Inventory, Sales or
 * Accounting, with a link back to the record. Goes through the outbox, so it waits if that system is off.
 */
final class SendToSystem
{
    /**
     * $about(record): [what it is, e.g. "PO-0012 · Amaron", path in this system's panel, location id or null].
     * $links: [receiving system => fn (record): [system, path] or null for no Open button], where that system has its own page for the record.
     *
     * @param  array<string, Closure>  $links
     */
    public static function make(string $from, Closure $about, array $links = []): Action
    {
        return Action::make('sendToSystem')->label('Send to another system')->icon('heroicon-o-paper-airplane')->color('gray')
            ->modalHeading(fn (Model $record) => 'Send a message about '.$about($record)[0])
            ->modalDescription('It appears in the bell of the other system, with a link to this record. If that system is off, it arrives when it is back.')
            ->modalSubmitActionLabel('Send')
            ->schema([
                Select::make('to')->label('Send to')->required()->native(false)
                    ->options(collect(Notices::SYSTEMS)->reject(fn ($s) => $s === $from)->mapWithKeys(fn ($s) => [$s => Systems::label($s)])->all()),
                Textarea::make('message')->required()->maxLength(500)->rows(3)->placeholder('For example: please check the defective units on this order.'),
            ])
            ->action(function (Model $record, array $data) use ($from, $about, $links) {
                [$label, $path, $location] = $about($record) + [null, null, null];
                $link = isset($links[$data['to']]) ? $links[$data['to']]($record) : [$from, $path];
                Act::run(fn () => Notices::manual($from, $data['to'], $label, $link, $data['message'], Staff::name(), $location),
                    'Message sent to '.Systems::label($data['to']));
            });
    }
}
