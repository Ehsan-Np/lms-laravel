<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Attachment extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'uploader_id', 'conversation_id', 'assignment_submission_id', 'course_lesson_id', 'disk_path', 'original_name', 'mime_type', 'size_bytes'];

    protected $hidden = ['disk_path'];

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assignmentSubmission()
    {
        return $this->belongsTo(AssignmentSubmission::class);
    }

    public function courseLesson()
    {
        return $this->belongsTo(CourseLesson::class);
    }
}
