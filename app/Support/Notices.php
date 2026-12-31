<?php

namespace App\Support;

use App\Link\LinkUnavailable;
use App\Link\Outbox;
use App\Link\Ref;
use App\Link\Refs;
use Filament\Actions\Action;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

/**
 * The bell at the top of Procurement, Inventory, Sales and Accounting (HQ has none).
 *
 * A message for the same system is saved straight away. A message for another system goes through the outbox
 * (event "notify"), so it waits while that system is off and arrives at the next sync. The receiving system gives
 * it to its own users: those at the message's location and those with no location, or everyone if no location.
 * Each message has a key; the same key twice never makes a second message (sender retries, hourly checks).
 */
final class Notices
{
    /** Systems with the bell. */
    public const SYSTEMS = ['procurement', 'inventory', 'sales', 'accounting'];

    public const KEEP_DAYS = 30;

    /** While true (the demo build), nothing is sent: three months of history would fill the bell with old news. */
    private static bool $quiet = false;

    public static function isQuiet(): bool
    {
        return self::$quiet;
    }

    public static function quietly(callable $work): mixed
    {
        $was = self::$quiet;
        self::$quiet = true;
        try {
            return $work();
        } finally {
            self::$quiet = $was;
        }
    }

    /**
     * Sends a message to the users of $to.
     * $link: [system, path in that system's panel] (e.g. ['inventory', 'stock?search=NS60']), or a full URL, or null.
     * $only: 'managers' to reach only managers and admins.
     * $linkOnly: 'managers' to give only managers and admins the Open button (everyone still gets the message).
     */
    public static function send(string $from, string $to, string $key, string $title, string $body, array|string|null $link = null,
        ?string $locationId = null, ?string $only = null, ?string $linkOnly = null): void
    {
        if (self::$quiet || ! in_array($to, self::SYSTEMS, true)) {
            return;
        }
        $payload = ['key' => $key, 'title' => mb_substr($title, 0, 150), 'body' => mb_substr($body, 0, 1000), 'from' => $from,
            'link' => $link, 'location_id' => $locationId, 'only' => $only, 'link_only' => $linkOnly];
        if ($from === $to) {
            try {
                self::deliver($to, $payload);
            } catch (LinkUnavailable) {
                Outbox::add($to, $to, 'notify', mb_substr($key, 0, 150), $payload); // HQ knows who gets it: tried again when HQ is on
            }

            return;
        }
        $db = DB::connection($from);
        if ($db->table('link_outbox')->where(['destination' => $to, 'kind' => 'notify', 'record_id' => mb_substr($key, 0, 150)])->exists()) {
            return; // already sent (or waiting to be sent)
        }
        Outbox::add($from, $to, 'notify', mb_substr($key, 0, 150), $payload);
    }

    /** The delivery of one purchase order in Inventory, opened with its products, also when it is already received. */
    public static function deliveryLink(string $poId, string $poNumber): array
    {
        return ['inventory', 'deliveries?'.http_build_query(['search' => $poNumber, 'tab' => 'all',
            'tableAction' => 'view', 'tableActionRecord' => $poId])];
    }

    /**
     * A message written by a person about one record ($about, e.g. "PO-0012 · Amaron"), with a link to it ([system, path]) or none.
     * Sales and Inventory get it at the record's location (and those with no location); the others everyone.
     */
    public static function manual(string $from, string $to, string $about, ?array $link, string $message, string $sender, ?string $locationId = null): void
    {
        $message = trim($message);
        if (! in_array($to, array_diff(self::SYSTEMS, [$from]), true) || $message === '') {
            throw ValidationException::withMessages(['message' => 'Choose another system and write a message.']);
        }
        self::send($from, $to, 'manual:'.Str::uuid(), "$sender (".Systems::label($from)."): $about", mb_substr($message, 0, 500),
            $link, in_array($to, ['sales', 'inventory'], true) ? $locationId : null);
    }

    /** Event "notify" from another system's outbox. Safe to run twice. */
    public static function receive(string $system, array $p): void
    {
        if (! isset($p['key'], $p['title'])) {
            throw new InvalidArgumentException('A message needs a key and a title.');
        }
        self::deliver($system, $p);
    }

    /** Saves the message for every person of $system it is meant for, asked from HQ. Returns how many were saved. Throws LinkUnavailable when HQ is off. */
    public static function deliver(string $system, array $p): int
    {
        if (self::$quiet) {
            return 0;
        }
        $model = Systems::loginModel($system);
        $roles = ($p['only'] ?? null) === 'managers' ? ['admin', 'manager'] : ['admin', ...Systems::roles($system)];
        $place = $p['location_id'] ?? null;
        $users = Refs::fetch('staff')->filter(fn (Ref $s) => $s->active && ($s->payload['is_admin'] || in_array($s->payload['role'], $roles, true))
            && ($place === null || ($s->payload['location_id'] ?? null) === null || strtolower($s->payload['location_id']) === strtolower($place)))
            ->map(fn (Ref $s) => $model::fromHq($s->payload + ['id' => $s->id, 'name' => $s->name, 'email' => $s->code, 'active' => true]))->values();
        if ($users->isEmpty()) {
            return 0;
        }

        $message = Notification::make()->title($p['title'])->body($p['body'] ?? null)
            ->icon(($p['icon'] ?? null) ?: 'heroicon-o-bell')->iconColor('primary');
        $url = self::url($p['link'] ?? null);
        if ($url !== null) {
            $message->actions([Action::make('open')->label('Open')->url($url)->markAsRead()]);
        }
        $data = $message->getDatabaseMessage() + ['from' => $p['from'] ?? $system];
        $withLink = json_encode($data);
        $withoutLink = json_encode(['actions' => []] + $data);
        $managersOnly = ($p['link_only'] ?? null) === 'managers';

        $ids = $users->mapWithKeys(fn ($user) => [Uuid::uuid5(Uuid::NAMESPACE_URL, "autobattery:notice:$system:{$p['key']}:{$user->getKey()}")->toString() => $user]);
        $db = DB::connection($system);
        $have = $db->table('notifications')->whereIn('id', $ids->keys()->all())->pluck('id')->map(fn ($id) => strtolower($id))->all();
        $rows = [];
        foreach ($ids as $id => $user) {
            if (! in_array($id, $have, true)) {
                $rows[] = ['id' => $id, 'type' => DatabaseNotification::class, 'notifiable_type' => $model, 'notifiable_id' => $user->getKey(),
                    'data' => $managersOnly && ! $user->isManager() ? $withoutLink : $withLink, 'read_at' => null, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            $db->table('notifications')->insert($chunk);
        }

        return count($rows);
    }

    /**
     * Where the Open button goes, worked out on the receiving computer: a system run here gets a path on this computer,
     * another system its address from .env (PROCUREMENT_URL etc). Unknown address: no button, the text says enough.
     */
    public static function url(array|string|null $link): ?string
    {
        if (is_string($link)) {
            return preg_match('#^(https?://|/)#', $link) ? $link : null;
        }
        if (! is_array($link) || count($link) !== 2 || ! in_array($link[0], Systems::ALL, true)) {
            return null;
        }
        [$system, $path] = $link;
        $base = Systems::runsHere($system) ? '/'.$system : Systems::url($system);

        return $base === null ? null : $base.'/'.ltrim((string) $path, '/');
    }

    /** Deletes messages older than 30 days. Returns how many. */
    public static function cleanUp(string $system): int
    {
        return DB::connection($system)->table('notifications')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
