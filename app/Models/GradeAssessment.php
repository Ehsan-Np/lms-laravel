<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradeAssessment extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'classroom_id', 'report_period_id', 'policy_profile_id', 'subject_code',
        'subject_name', 'component_code', 'title', 'maximum_score', 'status', 'revision', 'created_by',
        'submitted_by', 'submitted_at', 'published_by', 'published_at',
    ];

    protected function casts(): array
    {
        return ['maximum_score' => 'decimal:2', 'revision' => 'integer', 'submitted_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function entries()
    {
        return $this->hasMany(GradeEntry::class, 'assessment_id');
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function reportPeriod()
    {
        return $this->belongsTo(GradeReportPeriod::class);
    }

    public function policyProfile()
    {
        return $this->belongsTo(GradingPolicyProfile::class, 'policy_profile_id');
    }
}
