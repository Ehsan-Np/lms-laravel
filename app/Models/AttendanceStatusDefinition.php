<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceStatusDefinition extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'code', 'label', 'classification', 'counts_as_opportunity', 'effective_from',
        'effective_until', 'status', 'created_by', 'retired_by', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'effective_until' => 'date:Y-m-d',
            'retired_at' => 'datetime',
            'counts_as_opportunity' => 'boolean',
        ];
    }
}
