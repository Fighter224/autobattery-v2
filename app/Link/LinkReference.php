<?php

namespace App\Link;

use Illuminate\Database\Eloquent\Model;

/** A copy of a record owned by another system. Always query it on a system's connection: LinkReference::on('sales'). */
class LinkReference extends Model
{
    protected $table = 'link_references';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'active' => 'boolean', 'synced_at' => 'datetime'];
    }
}
