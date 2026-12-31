<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CourseLesson extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'course_id', 'title', 'body', 'content_type', 'resource_url', 'position', 'is_published'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'is_published' => 'boolean'];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function progress()
    {
        return $this->hasMany(LessonProgress::class, 'lesson_id');
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'course_lesson_id');
    }
}
