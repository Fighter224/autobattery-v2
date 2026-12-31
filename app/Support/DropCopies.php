<?php

namespace App\Support;

use App\Link\Link;
use App\Link\LinkUnavailable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Run once per system (not HQ) by its migration: removes the tables that were copies of another system's data. Before the users
 * table goes, every "who did it" number is changed from this system's own number to HQ's number for the same person (same email).
 * Stops without changing anything when HQ cannot be asked, or does not know someone who is named in a record.
 */
final class DropCopies
{
    /** Columns that point to a person. */
    private const PEOPLE = [
        'procurement' => ['purchase_orders' => ['created_by'], 'receipts' => ['received_by']],
        'inventory' => [],
        'sales' => ['invoices' => ['created_by'], 'payments' => ['recorded_by']],
        'accounting' => ['supplier_bills' => ['recorded_by'], 'supplier_payments' => ['recorded_by'], 'operating_expenses' => ['submitted_by', 'approved_by']],
    ];

    /** Added while numbers are being changed, so a new number is never mistaken for an old one. */
    private const ASIDE = 1_000_000_000;

    public static function from(string $system): void
    {
        $schema = Schema::connection($system);
        if ($schema->hasTable('users') && DB::connection($system)->table('users')->exists()) {
            DB::connection($system)->transaction(fn () => self::usePeopleOfHq($system)); // all numbers or none
        }
        foreach (['users', 'password_reset_tokens', 'link_cursors', 'link_references'] as $table) {
            $schema->dropIfExists($table);
        }
    }

    /** Procurement's copy of what was in each delivery. Goes only when Inventory has every line with the same numbers. */
    public static function receiptLines(): void
    {
        $schema = Schema::connection('procurement');
        if ($schema->getConnection()->pretending()) { // scripts/build-sql.php: a new, empty database
            $schema->drop('receipt_lines');

            return;
        }
        if (! $schema->hasTable('receipt_lines')) {
            return;
        }
        $key = fn ($receipt, $line, $good, $bad) => strtolower("$receipt $line").' '.(int) $good.' '.(int) $bad;
        $here = DB::connection('procurement')->table('receipt_lines')->get(['receipt_id', 'purchase_order_line_id', 'good_qty', 'defective_qty']);
        foreach ($here->groupBy('receipt_id')->chunk(200) as $some) {
            try {
                $answer = Link::call('inventory', 'feed.deliveries', ['ids' => $some->keys()->all()])['records'] ?? [];
            } catch (LinkUnavailable $e) {
                throw new RuntimeException('Nothing was changed: Inventory must be on and updated first, because it now keeps what was in each delivery. '.$e->getMessage(), previous: $e);
            }
            $there = collect($answer)->flatMap(fn (array $d) => array_map(fn (array $l) => $key($d['id'], $l['line_id'], $l['good_qty'], $l['defective_qty']), $d['payload']['lines']))->flip();
            $missing = $some->flatten(1)->reject(fn ($l) => $there->has($key($l->receipt_id, $l->purchase_order_line_id, $l->good_qty, $l->defective_qty)))->count();
            if ($missing > 0) {
                throw new RuntimeException("Nothing was changed: Inventory does not have $missing of the received lines kept here, so removing them would lose data.");
            }
        }
        $schema->drop('receipt_lines');
    }

    private static function usePeopleOfHq(string $system): void
    {
        $db = DB::connection($system);
        $hq = self::hqNumbers();
        $here = $db->table('users')->pluck('email', 'id');
        $new = $here->map(fn (string $email) => $hq->get(strtolower($email)));

        $columns = collect(self::PEOPLE[$system])->flatMap(fn (array $names, string $table) => array_map(fn ($c) => [$table, $c], $names));
        $unknown = $columns->flatMap(fn (array $c) => $db->table($c[0])->whereIn($c[1], $new->filter(fn ($id) => $id === null)->keys()->all())->distinct()->pluck($c[1]))->unique();
        if ($unknown->isNotEmpty()) {
            throw new RuntimeException('Nothing was changed: HQ has no account for '.$unknown->map(fn ($id) => $here[$id])->implode(', ')
                .', who is named in '.Systems::label($system).'\'s records. Add them in HQ → Staff with the same email, then run this again.');
        }

        // Messages of people HQ does not know can never be opened again.
        $db->table('notifications')->whereNotIn('notifiable_id', $new->filter()->keys()->all())->delete();
        foreach ([...$columns, ['notifications', 'notifiable_id']] as [$table, $column]) {
            $db->table($table)->whereNotNull($column)->increment($column, self::ASIDE);
            foreach ($new->filter() as $old => $id) {
                $db->table($table)->where($column, self::ASIDE + $old)->update([$column => $id]);
            }
            // Numbers that never had a user here were HQ's already.
            $db->table($table)->where($column, '>=', self::ASIDE)->decrement($column, self::ASIDE);
        }
    }

    /** @return Collection<string, int> email => HQ's number */
    private static function hqNumbers(): Collection
    {
        try {
            $staff = Link::call('hq', 'feed.staff')['records'] ?? [];
        } catch (LinkUnavailable $e) {
            throw new RuntimeException('Nothing was changed: HQ must be on for this update, because it now keeps every account. '.$e->getMessage(), previous: $e);
        }
        if ($staff === [] || ! ctype_digit((string) $staff[0]['id'])) {
            throw new RuntimeException('Nothing was changed: update HQ first (git pull, then php artisan autobattery:install on the HQ computer).');
        }

        return collect($staff)->mapWithKeys(fn (array $s) => [strtolower($s['code']) => (int) $s['id']]);
    }
}
