<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportRosterEvent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'assignment_id', 'service_date', 'status', 'recorded_at', 'recorded_by'];

    protected function casts(): array
    {
        return ['service_date' => 'date', 'recorded_at' => 'datetime'];
    }

    public function assignment()
    {
        return $this->belongsTo(TransportAssignment::class, 'assignment_id');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
