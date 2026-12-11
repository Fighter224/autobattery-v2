<?php

namespace App\Systems\Accounting\Models;

use App\Support\SystemModel;

class OperatingExpense extends SystemModel
{
    protected $connection = 'accounting';

    public const CATEGORIES = [
        'rent' => 'Rent', 'utilities' => 'Utilities', 'salary' => 'Salary', 'transport' => 'Transport',
        'maintenance' => 'Maintenance', 'marketing' => 'Marketing', 'other' => 'Other',
    ];

    public const STATUSES = ['submitted' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'incurred_at' => 'date', 'approved_at' => 'datetime'];
    }
}
