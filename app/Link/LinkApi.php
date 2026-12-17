<?php

namespace App\Link;

use App\Backup\Backup;
use App\Backup\Shelf;
use App\Support\Systems;
use App\Systems\Accounting\Actions\ReceiptsToBill;
use App\Systems\Inventory\Actions\StockLedger;
use InvalidArgumentException;

/**
 * What each system answers to the others.
 *
 *   feed.<name>  a full list of records it owns, for the others to copy
 *   event        an event sent from another system's outbox
 *   summary      headline figures for the HQ dashboard
 *   report       figures for one dashboard chart (see Reports)
 *   table        one page of a table, to show live in another system (see Tables)
 *   login        checks an email and password (HQ), when an HQ account signs in to another system
 *   backup.*     HQ keeps the other systems' backups (store, list, get); every other system can send its own (make)
 *   ping         answers ok, to test the link
 *   stock        units on hand of every battery at one location (Inventory), for the sales screen
 */
final class LinkApi
{
    /**
     * IDs cross between systems in small letters only. SQL Server gives them in capitals, and SQLite and PostgreSQL
     * would take the same ID in capitals for a different record.
     */
    public static function handle(string $system, string $action, array $data): array
    {
        return self::smallIds(self::answer($system, $action, self::smallIds($data)));
    }

    public static function smallIds(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $key = is_string($key) && self::isId($key) ? strtolower($key) : $key;
            $out[$key] = is_array($value) ? self::smallIds($value) : (is_string($value) && self::isId($value) ? strtolower($value) : $value);
        }

        return $out;
    }

    private static function isId(string $value): bool
    {
        return strlen($value) === 36 && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private static function answer(string $system, string $action, array $data): array
    {
        if ($action === 'summary') {
            return Summary::for($system, $data['branch'] ?? null);
        }
        if ($action === 'report') {
            return Reports::run($system, (string) ($data['name'] ?? ''), $data['branch'] ?? null);
        }

        if ($action === 'table') {
            return Tables::page($system, (string) ($data['name'] ?? ''), (string) ($data['search'] ?? ''), (int) ($data['page'] ?? 1));
        }
        if ($action === 'ping') {
            return ['ok' => true, 'system' => $system];
        }

        if ($action === 'backup.make' && $system !== 'hq') {
            $gz = Backup::snapshot($system);

            return ['data' => base64_encode($gz), 'sha256' => hash('sha256', $gz)];
        }

        return match ("$system:$action") {
            'hq:backup.store' => Shelf::hq()->put(self::backupOf($data), Backup::unpack($data), $data),
            'hq:backup.list' => ['backups' => Shelf::hq()->list(self::backupOf($data))],
            'hq:backup.get' => self::sendBackup(Shelf::hq()->get(self::backupOf($data), (string) ($data['id'] ?? ''))),
            'hq:login' => ['staff' => StaffLogins::check((string) ($data['email'] ?? ''), (string) ($data['password'] ?? ''))],
            'hq:feed.locations' => ['records' => Feeds::locations()],
            'hq:feed.staff' => ['records' => Feeds::staff()],
            'inventory:feed.products' => ['records' => Feeds::products()],
            'procurement:feed.suppliers' => ['records' => Feeds::suppliers()],
            'inventory:stock' => ['on_hand' => StockLedger::onHand((string) ($data['location_id'] ?? ''))],
            'inventory:event' => self::event($data, [
                'receipt.posted' => fn (array $p) => StockLedger::receiveGoods($p),
                'invoice.issued' => fn (array $p) => StockLedger::sell($p),
                'invoice.cancelled' => fn (array $p) => StockLedger::returnSale($p),
            ]),
            'accounting:event' => self::event($data, [
                'receipt.posted' => fn (array $p) => ReceiptsToBill::store($p),
            ]),
            default => throw new InvalidArgumentException("Unknown link request $system:$action"),
        };
    }

    /** Which system's backups are meant. HQ's own are never sent over the link. */
    private static function backupOf(array $data): string
    {
        $system = (string) ($data['system'] ?? '');
        if ($system === 'hq' || ! in_array($system, Systems::ALL, true)) {
            throw new InvalidArgumentException('Unknown system for a backup.');
        }

        return $system;
    }

    private static function sendBackup(array $backup): array
    {
        return ['data' => base64_encode($backup['gz']), 'sha256' => $backup['info']['sha256']];
    }

    /** Every handler is safe to run twice with the same event: the sender retries until it gets an answer. */
    private static function event(array $data, array $handlers): array
    {
        $kind = $data['kind'] ?? '';
        if (! isset($handlers[$kind])) {
            throw new InvalidArgumentException("Unknown event $kind");
        }
        $handlers[$kind]($data['payload'] ?? []);

        return ['ok' => true, 'event_id' => $data['event_id'] ?? null];
    }
}
