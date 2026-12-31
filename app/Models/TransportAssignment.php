<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportAssignment extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'route_id', 'stop_id', 'student_id', 'starts_on', 'ends_on', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function route()
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function stop()
    {
        return $this->belongsTo(TransportStop::class, 'stop_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function rosterEvents()
    {
        return $this->hasMany(TransportRosterEvent::class, 'assignment_id');
    }
}
