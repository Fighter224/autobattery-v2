<?php

namespace App\Models;

use App\Support\Systems;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A staff login. Each system has its own users table in its own database; see App\Models\Logins.
 * The logins are managed at HQ and copied to the other systems by the data link.
 */
abstract class User extends Authenticatable implements FilamentUser, HasName
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['is_admin' => false, 'role' => 'manager', 'active' => true];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_admin' => 'boolean', 'active' => 'boolean'];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active && ($this->is_admin || $this->role === 'admin' || in_array($this->role, Systems::roles($panel->getId()), true));
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    public function isManager(): bool
    {
        return $this->is_admin || in_array($this->role, ['admin', 'manager'], true);
    }
}
