<?php

namespace App\Link;

use App\Models\Logins\HqUser;
use App\Models\Logins\StaffMember;
use App\Support\Systems;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Signing in. Only HQ has a users table. The other systems send the email and password to HQ's API; when HQ accepts them,
 * what HQ says about the person (name, role, branch) is kept in the login session and nowhere else. So nobody can sign in while
 * HQ is off, but people already signed in can go on working.
 */
final class StaffLogins extends EloquentUserProvider
{
    /** Seconds before HQ is asked again if a signed-in person may still sign in (switched off, new role or branch). */
    public const CHECK_EVERY = 300;

    /** @var array<string, ?array> answers from HQ during this request (signing in checks the password twice) */
    private array $answers = [];

    public function __construct(Hasher $hasher, string $model, private readonly string $system)
    {
        parent::__construct($hasher, $model);
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        if ($this->system === 'hq') {
            return parent::retrieveById($identifier);
        }
        $kept = session($this->key());
        if (! is_array($kept) || (string) ($kept['staff']['id'] ?? '') !== (string) $identifier) {
            return null;
        }
        if ($kept['checked'] < now()->subSeconds(self::CHECK_EVERY)->getTimestamp()) {
            try {
                $kept['staff'] = Link::call('hq', 'staff', ['id' => (int) $identifier])['staff'] ?? null;
            } catch (LinkUnavailable) {
                // HQ is off: go on with what is known, and ask again later.
            }
            if ($kept['staff'] === null) {
                session()->forget($this->key());

                return null;
            }
            $kept['checked'] = now()->getTimestamp();
            session([$this->key() => $kept]);
        }

        return $this->person($kept['staff']);
    }

    /** "Remember me" would need a saved login here, so only HQ has it. */
    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        return $this->system === 'hq' ? parent::retrieveByToken($identifier, $token) : null;
    }

    public function updateRememberToken(Authenticatable $user, #[SensitiveParameter] $token): void
    {
        if ($this->system === 'hq') {
            parent::updateRememberToken($user, $token);
        }
    }

    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        if ($this->system === 'hq') {
            return parent::retrieveByCredentials($credentials);
        }
        $staff = $this->askHq($credentials);

        return $staff === null ? null : $this->person($staff);
    }

    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        if ($this->system === 'hq') {
            return parent::validateCredentials($user, $credentials);
        }
        $staff = $this->askHq(['email' => $user->email] + $credentials);
        if ($staff === null || (string) $staff['id'] !== (string) $user->getAuthIdentifier()) {
            return false;
        }
        session([$this->key() => ['staff' => $staff, 'checked' => now()->getTimestamp()]]);

        return true;
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if ($this->system === 'hq') {
            parent::rehashPasswordIfRequired($user, $credentials, $force);
        }
    }

    /** The person when HQ accepts the email and password, otherwise null. Throws LinkUnavailable when HQ is off. */
    private function askHq(#[SensitiveParameter] array $credentials): ?array
    {
        $email = (string) ($credentials['email'] ?? '');
        $password = (string) ($credentials['password'] ?? '');
        if ($email === '' || $password === '') {
            return null;
        }
        $key = hash('sha256', $email."\0".$password);
        if (! array_key_exists($key, $this->answers)) {
            $this->answers[$key] = Link::call('hq', 'login', ['email' => $email, 'password' => $password])['staff'] ?? null;
        }

        return $this->answers[$key];
    }

    private function key(): string
    {
        return 'staff.'.$this->system;
    }

    private function person(array $staff): StaffMember
    {
        return Systems::loginModel($this->system)::fromHq($staff);
    }

    /** HQ's side of signing in. */
    public static function check(string $email, #[SensitiveParameter] string $password): ?array
    {
        $user = HqUser::where('email', $email)->where('active', true)->first();

        return $user && Hash::check($password, $user->getAuthPassword()) ? self::about($user) : null;
    }

    /** HQ's side of asking again: null when the account is gone or switched off. */
    public static function find(int $id): ?array
    {
        $user = HqUser::whereKey($id)->where('active', true)->first();

        return $user ? self::about($user) : null;
    }

    /** What the other systems may know about a person. Not the password: "stamp" only changes when the password does, which signs them out. */
    public static function about(HqUser $u): array
    {
        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'is_admin' => $u->is_admin, 'active' => $u->active,
            'location_id' => $u->location_id, 'location_code' => $u->location?->code, 'location_name' => $u->location?->name,
            'stamp' => hash('sha256', 'autobattery:'.$u->getAuthPassword())];
    }
}
