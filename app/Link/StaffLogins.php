<?php

namespace App\Link;

use App\Models\Logins\HqUser;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Checks a sign-in. There are two kinds of account:
 * - the system's own account (no staff_uuid), checked against this system's database: works without HQ
 * - an HQ account (has a staff_uuid, or is not known here yet), checked by HQ each time: needs HQ to be online
 */
final class StaffLogins extends EloquentUserProvider
{
    /** @var array<string, ?array> answers from HQ during this request (signing in checks the password twice) */
    private array $answers = [];

    public function __construct(Hasher $hasher, string $model, private readonly string $system)
    {
        parent::__construct($hasher, $model);
    }

    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        $user = parent::retrieveByCredentials($credentials);
        if ($user === null && $this->system !== 'hq' && $this->askHq($credentials) !== null) {
            $user = parent::retrieveByCredentials($credentials); // new at HQ: copied here just now
        }

        return $user;
    }

    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        return $this->system === 'hq' || $user->staff_uuid === null
            ? parent::validateCredentials($user, $credentials)
            : $this->askHq($credentials) !== null;
    }

    /** The staff record when HQ accepts the email and password, otherwise null. Throws LinkUnavailable when HQ is offline. */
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
            if ($this->answers[$key] !== null) {
                Sync::copyStaffMember($this->system, $this->answers[$key]);
            }
        }

        return $this->answers[$key];
    }

    /** HQ's side of the check. */
    public static function check(string $email, #[SensitiveParameter] string $password): ?array
    {
        $user = HqUser::where('email', $email)->where('active', true)->whereNotNull('staff_uuid')->first();

        return $user && Hash::check($password, $user->getAuthPassword()) ? Feeds::staffRecord($user) : null;
    }
}
