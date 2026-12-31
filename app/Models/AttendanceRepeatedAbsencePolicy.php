<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRepeatedAbsencePolicy extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'enabled', 'lookback_days', 'threshold', 'threshold_mode', 'percentage_threshold', 'measurement_unit',
        'scope_mode', 'count_excused', 'count_late', 'late_weight', 'follow_up_action', 'cooldown_days', 'escalation_rules', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'lookback_days' => 'integer', 'threshold' => 'integer', 'percentage_threshold' => 'decimal:2',
            'count_excused' => 'boolean', 'count_late' => 'boolean', 'late_weight' => 'decimal:2', 'cooldown_days' => 'integer', 'escalation_rules' => 'array',
        ];
    }
}
