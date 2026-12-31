<?php

namespace App\Support;

use App\Database\Procedures;
use App\Link\Refs;
use Illuminate\Support\Carbon;

/** The Report page of each system, on screen and on paper: the rows of its stored procedure, with names, totals and formats. */
final class SystemReport
{
    /** title, what it shows, the choices it has, and its columns: key => [heading, kind, added up in the total line] */
    private const ABOUT = [
        'hq' => ['Staff by location', 'Active staff at every active location.', ['type'], [
            'code' => ['Code', 'text'], 'name' => ['Location', 'text'], 'city' => ['City', 'text'], 'location_type' => ['Type', 'word'],
            'staff' => ['Staff', 'count', true], 'managers' => ['Managers', 'count', true], 'storekeepers' => ['Storekeepers', 'count', true],
            'cashiers' => ['Cashiers', 'count', true], 'accountants' => ['Accountants', 'count', true], 'share' => ['Share of staff', 'percent']]],
        'procurement' => ['Buying by supplier', 'Goods received from each supplier. Defective units are not charged.', ['dates'], [
            'name' => ['Supplier', 'text'], 'orders' => ['Orders', 'count', true], 'deliveries' => ['Deliveries', 'count', true],
            'batteries' => ['Batteries on price list', 'count'], 'bought' => ['Bought (RM)', 'money', true], 'defective' => ['Defective (RM)', 'money', true],
            'share' => ['Share of buying', 'percent']]],
        'inventory' => ['Stock and sales', 'Stock now, and what was received and sold in the period.', ['dates', 'location'], [
            'sku' => ['SKU', 'text'], 'name' => ['Battery', 'text'], 'brand' => ['Brand', 'text'], 'received' => ['Received', 'count', true],
            'sold' => ['Sold', 'count', true], 'on_hand' => ['On hand now', 'count', true], 'stock_value' => ['Stock value (RM)', 'money', true]]],
        'sales' => ['Best-selling batteries', 'Batteries on issued and completed invoices.', ['dates', 'location'], [
            'sku' => ['SKU', 'text'], 'name' => ['Battery', 'text'], 'units' => ['Units sold', 'count', true], 'with_warranty' => ['With warranty', 'count', true],
            'invoices' => ['Invoices', 'count'], 'customers' => ['Customers', 'count'], 'sales' => ['Sales (RM)', 'money', true], 'share' => ['Share of sales', 'percent']]],
        'accounting' => ['Supplier balances', 'Bills dated in the period, and what was paid on them up to now.', ['dates'], [
            'supplier' => ['Supplier', 'text'], 'bills' => ['Bills', 'count', true], 'billed' => ['Billed (RM)', 'money', true], 'paid' => ['Paid (RM)', 'money', true],
            'owed' => ['Still owed (RM)', 'money', true], 'overdue' => ['Overdue (RM)', 'money', true], 'last_paid' => ['Last payment', 'date']]],
    ];

    public const TYPES = ['headquarters' => 'Headquarters', 'warehouse' => 'Warehouse', 'branch' => 'Branch'];

    public static function title(string $system): string
    {
        return self::ABOUT[$system][0];
    }

    /** Whether the report of this system can be narrowed down by "dates", "location" or "type". */
    public static function has(string $system, string $choice): bool
    {
        return in_array($choice, self::ABOUT[$system][2], true);
    }

    /** @return array<string, string> location id => name, for the location choice; branch accounts only have their own */
    public static function locations(string $system): array
    {
        if (! self::has($system, 'location')) {
            return [];
        }
        $all = Refs::options($system, 'location');

        return Staff::ownBranchOnly() ? array_intersect_key($all, [(string) Staff::locationId() => true]) : $all;
    }

    /** @param array{from?: mixed, to?: mixed, location?: mixed, type?: mixed} $choices as sent by the browser */
    public static function make(string $system, array $choices): array
    {
        [$title, $about, , $columns] = self::ABOUT[$system];
        $day = fn (mixed $v, Carbon $else) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::createFromFormat('!Y-m-d', $v) : $else;
        [$from, $to] = [$day($choices['from'] ?? null, now()->startOfMonth()), $day($choices['to'] ?? null, today())];
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $locations = self::locations($system);
        $location = isset($locations[$choices['location'] ?? '']) ? $choices['location'] : null;
        $type = isset(self::TYPES[$choices['type'] ?? '']) ? $choices['type'] : null;
        $noBranch = false;
        if (self::has($system, 'location') && Staff::ownBranchOnly()) {
            $location = Staff::locationId();
            $noBranch = $location === null;
        }

        $rows = $noBranch ? [] : array_map(fn (object $r) => (array) $r, Procedures::run($system, [
            'p_from' => $from->toDateString(), 'p_to' => $to->copy()->addDay()->toDateString(), 'p_today' => today()->toDateString(),
            'p_location' => $location, 'p_type' => $type,
        ]));
        if ($system === 'accounting') { // suppliers belong to Procurement: their names are read from there
            $rows = array_map(fn (array $r) => ['supplier' => Refs::name('accounting', 'supplier', strtolower($r['supplier_ref'])) ?? 'Unknown supplier'] + $r, $rows);
        }

        $chosen = array_filter([
            self::has($system, 'dates') ? $from->format('j M Y').' to '.$to->format('j M Y') : null,
            self::has($system, 'location') ? ($locations[$location] ?? ($noBranch ? Staff::NO_BRANCH : 'All locations')) : null,
            self::has($system, 'type') ? ($type ? self::TYPES[$type] : 'All locations') : null,
        ]);

        return [
            'system' => $system, 'title' => $title, 'about' => $about, 'chosen' => implode(' · ', $chosen), 'time' => now()->format('j M Y, H:i'),
            'headings' => array_map(fn ($c) => ['name' => $c[0], 'number' => in_array($c[1], ['count', 'money', 'percent'], true)], $columns),
            'rows' => array_map(fn (array $r) => array_map(fn ($key) => self::show($r[$key] ?? null, $columns[$key][1]), array_combine(array_keys($columns), array_keys($columns))), $rows),
            'totals' => $rows === [] ? [] : array_map(fn ($c, $key) => ($c[2] ?? false) ? self::show(array_sum(array_column($rows, $key)), $c[1]) : null, $columns, array_keys($columns)),
        ];
    }

    private static function show(mixed $value, string $kind): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            $kind === 'count' => number_format((float) $value),
            $kind === 'money' => number_format((float) $value, 2),
            $kind === 'percent' => number_format((float) $value, 1).'%',
            $kind === 'date' => Carbon::parse($value)->format('j M Y'),
            $kind === 'word' => ucfirst((string) $value),
            default => (string) $value,
        };
    }
}
