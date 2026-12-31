<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRepeatedAbsenceFollowup extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'policy_id', 'student_id', 'source_event_id', 'created_by',
        'assigned_to_membership_id', 'acknowledged_by', 'status', 'contact_method',
        'contact_result', 'context_note', 'acknowledged_at', 'last_contacted_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'contact_result' => 'encrypted',
            'context_note' => 'encrypted',
            'acknowledged_at' => 'datetime',
            'last_contacted_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function policy()
    {
        return $this->belongsTo(AttendanceRepeatedAbsencePolicy::class, 'policy_id');
    }

    public function sourceEvent()
    {
        return $this->belongsTo(AttendanceRepeatedAbsenceEvent::class, 'source_event_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignedMembership()
    {
        return $this->belongsTo(OrganizationMembership::class, 'assigned_to_membership_id');
    }

    public function actions()
    {
        return $this->hasMany(AttendanceRepeatedAbsenceFollowupAction::class, 'followup_id');
    }
}
