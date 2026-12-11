<?php

namespace App\Support;

use App\Models\User;
use Filament\Facades\Filament;

/** The person signed in to the current system. */
final class Staff
{
    public static function user(): ?User
    {
        return Filament::auth()->user();
    }

    public static function id(): ?int
    {
        return self::user()?->getKey();
    }

    public static function name(): string
    {
        return self::user()?->name ?? 'system';
    }

    public static function isManager(): bool
    {
        return (bool) self::user()?->isManager();
    }

    /** Cashiers and storekeepers work for one branch only; managers and admins work for every branch. */
    public static function ownBranchOnly(): bool
    {
        return self::user() !== null && ! self::isManager();
    }

    /** The location the signed-in person works at (copied from HQ), if any. */
    public static function locationId(): ?string
    {
        $user = self::user();

        return $user?->location_ref ?? $user?->location_id ?? null;
    }
}
