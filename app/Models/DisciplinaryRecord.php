<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DisciplinaryRecord extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'student_id', 'classroom_id', 'incident_date', 'category', 'summary',
        'details', 'action_taken', 'status', 'follow_up_on', 'archived_at', 'archived_by', 'archive_reason', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['incident_date' => 'date:Y-m-d', 'follow_up_on' => 'date:Y-m-d', 'archived_at' => 'datetime'];
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function appeals()
    {
        return $this->hasMany(DisciplinaryAppeal::class, 'record_id');
    }
}
