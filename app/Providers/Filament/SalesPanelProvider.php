<?php

namespace App\Providers\Filament;

use Filament\Support\Colors\Color;

class SalesPanelProvider extends SystemPanelProvider
{
    protected string $system = 'sales';

    protected string $namespace = 'Sales';

    public function __construct($app)
    {
        parent::__construct($app);
        $this->colour = Color::Green;
    }
}
