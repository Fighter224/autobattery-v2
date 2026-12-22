<?php

namespace App\Filament;

use App\Support\Proofs;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Illuminate\Database\Eloquent\Model;

/** The picture field on payment forms, and the "View picture" button wherever a payment or expense is shown. */
final class ProofPicture
{
    /**
     * A photo or screenshot. On a phone, the file chooser also offers the camera. Not saved by Filament: the action saves
     * it with Proofs::with, so it lands in the private pictures folder and HQ gets a copy.
     */
    public static function upload(string $label = 'Picture of the payment'): FileUpload
    {
        return FileUpload::make('proof')->label($label)->image()->acceptedFileTypes(array_keys(Proofs::TYPES))
            ->maxSize(Proofs::MAX_KB)->storeFiles(false)->imagePreviewHeight('160')
            ->helperText('Take a photo or choose a screenshot. JPG, PNG or WebP, up to 5 MB.');
    }

    /** @param  \Closure(Model): string  $none  what to say when the record has no picture */
    public static function action(?\Closure $none = null, string $name = 'picture'): Action
    {
        $look = fn (?Model $record) => self::look($record?->proof_path);

        return Action::make($name)->label('View picture')->icon('heroicon-o-photo')->color('gray')
            ->modalHeading('Picture')->modalWidth('3xl')->modalCancelActionLabel('Close')
            ->modalContent(fn (?Model $record) => view('filament.proof-picture', $look($record) + [
                'none' => $none ? $none($record) : 'No picture (recorded before pictures were added)',
            ]))
            // When neither the system that took it nor HQ answers: one button to ask again.
            ->modalSubmitAction(fn (Action $action, ?Model $record) => $look($record)['state'] === 'offline' ? $action->label('Try again') : false)
            ->action(fn (Action $action) => $action->halt()); // shows the modal again, which asks again
    }

    /** @return array{state: 'none'|'ok'|'missing'|'offline', src?: string, from?: string} */
    public static function look(?string $path): array
    {
        if (blank($path)) {
            return ['state' => 'none'];
        }

        // Asked once per request: the modal and its button both need it.
        $seen = request()->attributes;
        if ($seen->has("proof:$path")) {
            return $seen->get("proof:$path");
        }
        $seen->set("proof:$path", $look = (function () use ($path) {
            try {
                $found = Proofs::fetch($path);
            } catch (\InvalidArgumentException) {
                return ['state' => 'missing'];
            }
            if ($found['state'] !== 'ok') {
                return ['state' => $found['state']];
            }

            return ['state' => 'ok', 'from' => $found['from'],
                'src' => 'data:'.Proofs::mime($found['bytes']).';base64,'.base64_encode($found['bytes'])];
        })());

        return $look;
    }
}
