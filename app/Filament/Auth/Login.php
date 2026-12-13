<?php

namespace App\Filament\Auth;

use App\Link\LinkUnavailable;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Validation\ValidationException;

/** The sign-in page. Says so when an HQ account cannot be checked because HQ is offline. */
class Login extends BaseLogin
{
    public function authenticate(): ?LoginResponse
    {
        try {
            return parent::authenticate();
        } catch (LinkUnavailable $e) {
            report($e);
            throw ValidationException::withMessages([
                'data.email' => "HQ can't be reached, so HQ accounts can't sign in right now. Use this system's own account, or try again later.",
            ]);
        }
    }
}
