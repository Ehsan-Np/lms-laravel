<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CourseAssignment extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'course_id', 'created_by', 'title', 'instructions', 'points', 'due_at', 'allow_late', 'status', 'published_at'];

    protected function casts(): array
    {
        return ['points' => 'decimal:2', 'due_at' => 'datetime', 'allow_late' => 'boolean', 'published_at' => 'datetime'];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submissions()
    {
        return $this->hasMany(AssignmentSubmission::class, 'assignment_id');
    }
}
