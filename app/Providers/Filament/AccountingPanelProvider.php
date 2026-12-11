<?php

namespace App\Providers\Filament;

use Filament\Support\Colors\Color;

class AccountingPanelProvider extends SystemPanelProvider
{
    protected string $system = 'accounting';

    protected string $namespace = 'Accounting';

    public function __construct($app)
    {
        parent::__construct($app);
        $this->colour = Color::Blue;
    }
}
