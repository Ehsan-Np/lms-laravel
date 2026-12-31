<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradeReportPeriod extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'academic_year', 'name', 'period_type', 'starts_on', 'ends_on',
        'status', 'regulation_profile', 'regulation_version', 'regulation_source', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }
}
