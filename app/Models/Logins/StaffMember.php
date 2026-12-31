<?php

namespace App\Models\Logins;

use App\Link\Refs;
use App\Models\User;
use LogicException;

/**
 * A person signed in to a system other than HQ. There is no users table behind it: it is made from what HQ's API says, with HQ's own
 * number as id. The connection is only for the messages in the bell, which are this system's own.
 */
abstract class StaffMember extends User
{
    public static function fromHq(array $staff): static
    {
        $person = new static;
        $person->setRawAttributes(['id' => (int) $staff['id'], 'name' => $staff['name'], 'email' => $staff['email'], 'role' => $staff['role'],
            'is_admin' => (bool) $staff['is_admin'], 'active' => (bool) $staff['active'], 'location_ref' => $staff['location_id'] ?? null,
            'location_code' => $staff['location_code'] ?? null, 'location_name' => $staff['location_name'] ?? null,
            'password' => $staff['stamp'] ?? '', 'remember_token' => null], true);
        $person->exists = true;

        return $person;
    }

    /** From HQ's staff list. Throws LinkUnavailable when HQ is off. */
    public static function byEmail(string $email): ?static
    {
        $found = Refs::fetch('staff')->firstWhere('code', $email);

        return $found ? static::fromHq($found->payload + ['id' => $found->id, 'name' => $found->name, 'email' => $found->code, 'active' => $found->active]) : null;
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('Staff accounts are kept at HQ only.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('Staff accounts are kept at HQ only.');
    }
}
