<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class GradeReportSnapshotReview extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'snapshot_id', 'reviewer_id', 'decision', 'reason', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Grade report snapshot reviews are immutable.'));
        static::deleting(fn () => throw new LogicException('Grade report snapshot reviews are immutable.'));
    }

    public function snapshot()
    {
        return $this->belongsTo(GradeReportSnapshot::class, 'snapshot_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
