<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentSubmission extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'assignment_id', 'student_id', 'body', 'submitted_at', 'score', 'feedback', 'graded_by', 'graded_at'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'score' => 'decimal:2', 'graded_at' => 'datetime'];
    }

    public function assignment()
    {
        return $this->belongsTo(CourseAssignment::class, 'assignment_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function grader()
    {
        return $this->belongsTo(User::class, 'graded_by');
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'assignment_submission_id');
    }
}
