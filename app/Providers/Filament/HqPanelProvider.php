<?php

namespace App\Providers\Filament;

use Filament\Support\Colors\Color;

class HqPanelProvider extends SystemPanelProvider
{
    protected string $system = 'hq';

    protected string $namespace = 'Hq';

    public function __construct($app)
    {
        parent::__construct($app);
        $this->colour = Color::Red;
    }
}
