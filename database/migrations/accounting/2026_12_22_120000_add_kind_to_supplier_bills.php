<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting: bills made automatically from each delivery (event receipt.posted from Procurement).
 * - kind: goods (to pay) or defects (a record of the defective units, never paid).
 * - status: becomes a plain text column so it can also be "record" (the defect bills). The allowed values are kept in
 *   SupplierBill::STATUSES. Each database keeps an enum its own way, so the old rule is removed per database.
 * The bills made from one delivery have fixed ids (see ReceiptsToBill), so a delivery never gets two goods or two defect bills.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('accounting');
        $db = DB::connection('accounting');
        $table = $db->getTablePrefix().'supplier_bills';

        match ($db->getDriverName()) {
            // Enum is varchar + a check constraint: remove the check, the column stays text.
            'pgsql' => $db->statement("alter table \"$table\" drop constraint if exists \"{$table}_status_check\""),
            // The check constraint has a name SQL Server made up: find it and remove it.
            'sqlsrv' => $db->statement("declare @sql nvarchar(max) = N'';
                select @sql = @sql + N'alter table ' + quotename(object_name(parent_object_id)) + N' drop constraint ' + quotename(name) + N';'
                from sys.check_constraints where parent_object_id = object_id(N'$table') and col_name(parent_object_id, parent_column_id) = N'status';
                exec sp_executesql @sql;"),
            // SQLite (table rebuilt without the check) and MySQL / MariaDB (native enum).
            default => $s->table('supplier_bills', fn (Blueprint $t) => $t->string('status', 20)->default('unpaid')->change()),
        };

        $s->table('supplier_bills', function (Blueprint $t) {
            $t->string('kind', 20)->default('goods');
        });
    }

    public function down(): void
    {
        Schema::connection('accounting')->table('supplier_bills', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
