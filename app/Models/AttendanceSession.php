<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceSession extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'classroom_id', 'academic_year', 'attendance_date', 'period_number',
        'period_label', 'status', 'created_by', 'submitted_by', 'submitted_at', 'correction_reason',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'submitted_at' => 'datetime',
        ];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function records()
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
