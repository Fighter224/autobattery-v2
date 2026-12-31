<?php

namespace App\Filament\Auth;

use App\Link\LinkUnavailable;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;

/** The sign-in page. HQ checks every sign-in, so it says so when HQ is offline. */
class Login extends BaseLogin
{
    /** "Remember me" needs a users table, which only HQ has. */
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->visible(Filament::getCurrentPanel()->getId() === 'hq');
    }

    public function authenticate(): ?LoginResponse
    {
        try {
            return parent::authenticate();
        } catch (LinkUnavailable $e) {
            report($e);
            throw ValidationException::withMessages([
                'data.email' => "HQ can't be reached. Every sign-in is checked by HQ, so turn HQ on and try again.",
            ]);
        }
    }
}
