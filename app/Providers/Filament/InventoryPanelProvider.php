<?php

namespace App\Providers\Filament;

use Filament\Support\Colors\Color;

class InventoryPanelProvider extends SystemPanelProvider
{
    protected string $system = 'inventory';

    protected string $namespace = 'Inventory';

    public function __construct($app)
    {
        parent::__construct($app);
        $this->colour = Color::Amber;
    }
}
