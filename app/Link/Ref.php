<?php

namespace App\Link;

/** One record owned by another system, as its owner's API gave it just now. Never saved here. */
final class Ref
{
    public function __construct(public readonly string $id, public readonly ?string $code, public readonly string $name,
        public readonly bool $active, public readonly array $payload) {}

    public static function from(array $r): self
    {
        return new self((string) $r['id'], $r['code'] ?? null, (string) ($r['name'] ?? ''), (bool) ($r['active'] ?? true), (array) ($r['payload'] ?? []));
    }
}
