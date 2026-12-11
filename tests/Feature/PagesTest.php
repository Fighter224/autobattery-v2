<?php

namespace Tests\Feature;

use App\Models\Logins;
use App\Support\Systems;
use Filament\Facades\Filament;
use Tests\TestCase;

/** Every screen of every system opens for an admin. */
class PagesTest extends TestCase
{
    public function test_every_page_opens(): void
    {
        $this->syncAll();
        $models = ['hq' => Logins\HqUser::class, 'procurement' => Logins\ProcurementUser::class, 'inventory' => Logins\InventoryUser::class,
            'sales' => Logins\SalesUser::class, 'accounting' => Logins\AccountingUser::class];

        foreach (Systems::ALL as $system) {
            $user = $models[$system]::create(['name' => 'Admin', 'email' => "$system@test.my", 'password' => 'secret123', 'is_admin' => true, 'role' => 'admin']);
            $panel = Filament::getPanel($system);
            $urls = [url("/$system")];
            foreach ($panel->getResources() as $resource) {
                $urls[] = $resource::getUrl('index', panel: $system);
            }
            foreach ($urls as $url) {
                $this->actingAs($user, $system)->get($url)->assertOk();
            }
        }
    }
}
