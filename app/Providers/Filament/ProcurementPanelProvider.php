<?php

namespace App\Providers\Filament;

use Filament\Support\Colors\Color;

class ProcurementPanelProvider extends SystemPanelProvider
{
    protected string $system = 'procurement';

    protected string $namespace = 'Procurement';

    public function __construct($app)
    {
        parent::__construct($app);
        $this->colour = Color::Orange;
    }
}
