<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRepeatedAbsenceEvent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'policy_id', 'student_id', 'scope_key', 'status', 'absent_count', 'late_count',
        'excused_count', 'weighted_total', 'last_action', 'last_escalation_level', 'last_evaluated_at', 'last_action_at',
    ];

    protected function casts(): array
    {
        return [
            'absent_count' => 'integer', 'late_count' => 'integer', 'excused_count' => 'integer',
            'weighted_total' => 'decimal:2', 'last_escalation_level' => 'integer', 'last_evaluated_at' => 'datetime', 'last_action_at' => 'datetime',
        ];
    }
}
