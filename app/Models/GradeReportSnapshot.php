<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class GradeReportSnapshot extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'classroom_id', 'report_period_id', 'subject_code', 'version',
        'source_assessment_revisions', 'report_payload', 'status', 'published_by', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'source_assessment_revisions' => 'array',
            'report_payload' => 'array',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Published grade report snapshots are immutable.'));
        static::deleting(fn () => throw new LogicException('Published grade report snapshots are immutable.'));
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function reportPeriod()
    {
        return $this->belongsTo(GradeReportPeriod::class);
    }

    public function review()
    {
        return $this->hasOne(GradeReportSnapshotReview::class, 'snapshot_id');
    }
}
