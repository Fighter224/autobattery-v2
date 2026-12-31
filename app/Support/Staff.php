<?php

namespace App\Support;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

/** The person signed in to the current system. */
final class Staff
{
    public static function user(): ?User
    {
        return Filament::getCurrentPanel() ? Filament::auth()->user() : null; // no panel: a scheduled command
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

    public const NO_BRANCH = 'Your account has no branch yet. Ask HQ to set your location.';

    /**
     * The branch a record is saved for: always their own for branch accounts, whatever the form sent; the chosen one for managers.
     * Refused when a branch account has no branch.
     */
    public static function branchFor(?string $chosen): ?string
    {
        if (! self::ownBranchOnly()) {
            return $chosen;
        }

        return self::locationId() ?? throw ValidationException::withMessages(['location_ref' => self::NO_BRANCH]);
    }

    /** The note under a branch field. */
    public static function branchNote(): ?string
    {
        return self::ownBranchOnly() ? (self::locationId() ? 'Your account belongs to this branch.' : self::NO_BRANCH) : null;
    }

    /** The location the signed-in person works at (from HQ), if any. */
    public static function locationId(): ?string
    {
        $user = self::user();

        return $user?->location_ref ?? $user?->location_id ?? null;
    }
}
