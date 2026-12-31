<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseRevision extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'course_id', 'revision_number', 'changed_by', 'change_type', 'snapshot', 'created_at'];

    protected function casts(): array
    {
        return ['revision_number' => 'integer', 'snapshot' => 'array', 'created_at' => 'datetime'];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
