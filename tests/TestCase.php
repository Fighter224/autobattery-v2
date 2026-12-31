<?php

namespace Tests;

use App\Link\Refs;
use App\Link\StaffLogins;
use App\Link\Sync;
use App\Models\Logins\HqUser;
use App\Models\User;
use App\Support\Systems;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Every test gets five empty in-memory databases, one per system, with the starting data loaded and synced. */
abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (Systems::ALL as $system) {
            Artisan::call('migrate', ['--database' => $system, '--realpath' => true,
                '--path' => [database_path('migrations'), database_path("migrations/$system")]]);
        }
        foreach (['hq' => 'locations', 'inventory' => 'products', 'sales' => 'warranties'] as $system => $table) {
            foreach (array_chunk(json_decode(file_get_contents(database_path("starter/$system/$table.json")), true), 50) as $rows) {
                DB::connection($system)->table($table)->insert($rows);
            }
        }
        // The starting products have no selling price; tests sell them.
        DB::connection('inventory')->table('products')->update(['selling_price' => 300]);
        Refs::forget();
    }

    protected function syncAll(): void
    {
        foreach (Systems::ALL as $system) {
            Sync::run($system);
        }
    }

    /** Someone with an account at HQ, as $system knows them once signed in. */
    protected function person(string $system, string $email, array $about = []): User
    {
        $user = HqUser::firstOrCreate(['email' => $email], $about + ['name' => ucfirst(strtok($email, '@')), 'password' => 'secret123', 'role' => 'admin']);

        return $system === 'hq' ? $user : Systems::loginModel($system)::fromHq(StaffLogins::about($user));
    }
}
