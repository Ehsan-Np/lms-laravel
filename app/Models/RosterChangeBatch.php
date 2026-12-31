<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RosterChangeBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'classroom_id', 'actor_id', 'academic_year', 'effective_on', 'source',
        'status', 'change_count', 'rolled_back_by', 'applied_at', 'rolled_back_at',
    ];

    protected $hidden = ['organization_id', 'actor_id', 'rolled_back_by'];

    protected function casts(): array
    {
        return ['effective_on' => 'date', 'applied_at' => 'datetime', 'rolled_back_at' => 'datetime'];
    }

    public function items()
    {
        return $this->hasMany(RosterChangeItem::class, 'batch_id');
    }
}
