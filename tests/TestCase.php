<?php

namespace Tests;

use App\Link\Sync;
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
    }

    protected function syncAll(): void
    {
        foreach (Systems::ALL as $system) {
            Sync::run($system);
        }
    }
}
